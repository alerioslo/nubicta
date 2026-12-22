<?php

namespace Tests\Unit;

use App\Services\Ai\AiClient;
use App\Services\Mail\CompanyMailer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiClientTest extends TestCase
{
    public function test_sends_configured_temperature(): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'OK']]]])]);
        $client = new AiClient([
            'url' => 'https://bedrock-runtime.us-east-1.amazonaws.com/openai/v1',
            'token' => CompanyMailer::protect('secret'),
            'model' => 'us.openai.gpt-6-luna',
            'temperature' => 1,
        ]);

        $this->assertSame('OK', $client->chat([['role' => 'user', 'content' => 'Prueba']]));
        Http::assertSent(fn (Request $request) => (float) $request['temperature'] === 1.0);
    }

    public function test_existing_config_defaults_to_temperature_zero(): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'OK']]]])]);
        $client = new AiClient([
            'url' => 'https://api.example.test/v1',
            'token' => CompanyMailer::protect('secret'),
            'model' => 'test-model',
        ]);

        $this->assertSame('OK', $client->chat([['role' => 'user', 'content' => 'Prueba']]));
        Http::assertSent(fn (Request $request) => (float) $request['temperature'] === 0.0);
    }
}
