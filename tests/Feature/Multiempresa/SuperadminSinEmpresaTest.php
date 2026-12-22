<?php

namespace Tests\Feature\Multiempresa;

use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\GlobalCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SuperadminSinEmpresaTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        parent::tearDown();
    }

    public function test_superadmin_sin_empresas_funcionales_puede_entrar_a_configuracion_global(): void
    {
        GlobalCompany::ensureExists();
        $password = Str::password(24);
        $superadmin = User::factory()->create([
            'company_id' => GlobalCompany::ID,
            'active' => false,
            'password' => $password,
        ]);
        $superadmin->forceFill(['is_superadmin' => true])->save();

        $this->post('/login', ['email' => $superadmin->email, 'password' => $password])
            ->assertRedirect('/configuracion/global');
        $this->assertAuthenticatedAs($superadmin);

        $this->get('/configuracion/global')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Settings/Global')
                ->where('auth.company', null)
                ->where('auth.companies', [])
                ->where('auth.user.is_admin', true));

        $this->get('/')->assertRedirect('/configuracion/global');
        $this->get('/empresas/crear')->assertOk();
        $this->assertSame(GlobalCompany::ID, (int) $superadmin->fresh()->company_id);
    }
}
