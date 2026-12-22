<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Ai\AiClient;
use App\Services\Mail\CompanyMailer;
use App\Support\GlobalCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class GlobalSettingsController extends Controller
{
    public function index(): Response
    {
        $definition = config('settings_pages.ia');
        $values = $this->values();
        $secrets = collect($this->fields($definition))->where('type', 'password')->pluck('key');

        return Inertia::render('Settings/Global', [
            'superadmins' => User::query()->where('is_superadmin', true)->orderBy('name')
                ->get(['id', 'name', 'email']),
            'initialPassword' => session('superadmin_password'),
            'aiDef' => $definition,
            'aiValues' => [...$values, ...$secrets->mapWithKeys(fn ($key) => [$key => ''])->all()],
            'aiSecretsSet' => $secrets->filter(fn ($key) => filled($values[$key]))->values(),
        ]);
    }

    public function updateAi(Request $request): RedirectResponse
    {
        $definition = config('settings_pages.ia');
        $current = $this->values();
        $data = [];
        foreach ($this->fields($definition) as $field) {
            $key = $field['key'];
            $data[$key] = match ($field['type']) {
                'readonly' => $current[$key],
                'toggle' => $request->boolean($key),
                'number' => is_numeric($request->input($key)) ? 0 + $request->input($key) : ($field['default'] ?? 0),
                'password' => filled($request->input($key))
                    ? CompanyMailer::protect($request->input($key))
                    : $current[$key],
                default => mb_substr((string) $request->input($key, ''), 0, 5000),
            };
        }

        $this->saveAi($data);

        return $request->input('action') === 'test' ? $this->testAi() : back()->with('success', 'Configuración global guardada');
    }

    private function testAi(): RedirectResponse
    {
        $ai = new AiClient($this->values());
        if (! $ai->configured()) {
            return back()->with('error', 'Completa la URL de la API, el token y el modelo antes de probar la conexión.');
        }

        try {
            $answer = $ai->chat([['role' => 'user', 'content' => 'Responde únicamente con la palabra OK.']]);
        } catch (\Throwable $e) {
            return back()->with('error', 'No se pudo conectar con la IA: '.mb_substr($e->getMessage(), 0, 300));
        }

        return back()->with('success', 'Conexión exitosa con el modelo '.$ai->model().'. Respuesta: '.mb_substr(trim($answer), 0, 80));
    }

    private function fields(array $definition): array
    {
        return collect($definition['sections'])->flatMap(fn ($section) => $section['fields'])->all();
    }

    private function values(): array
    {
        $saved = json_decode((string) DB::table('app_settings')->where('company_id', GlobalCompany::ID)
            ->where('key', 'ia')->value('value'), true) ?: [];
        $values = [];
        foreach ($this->fields(config('settings_pages.ia')) as $field) {
            $values[$field['key']] = $saved[$field['key']] ?? $field['default'] ?? ($field['type'] === 'toggle' ? false : '');
        }

        return $values;
    }

    private function saveAi(array $data): void
    {
        GlobalCompany::ensureExists();
        DB::table('app_settings')->updateOrInsert(
            ['company_id' => GlobalCompany::ID, 'key' => 'ia'],
            ['value' => json_encode($data, JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now()]
        );
    }
}
