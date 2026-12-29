<?php

namespace Tests\Feature\Multiempresa;

use App\Http\Controllers\IndicatorsController;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Role;
use App\Models\User;
use App\Support\CurrentCompany;
use App\Support\Multiempresa\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Todo lo que antes leía `users.company_id` lee la empresa activa, y los listados de usuarios van por membresía. */
class LecturasEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private Company $uno;

    private Company $dos;

    protected function setUp(): void
    {
        parent::setUp();
        CurrentCompany::set(null);
        DB::table('departments')->insertOrIgnore(['code' => '73', 'name' => 'Tolima']);
        DB::table('municipalities')->insertOrIgnore(['code' => '73001', 'department_code' => '73', 'name' => 'Ibagué']);
        $this->uno = Company::create(['nit' => '900000001', 'business_name' => 'Empresa Uno', 'municipality_code' => '73001', 'department_code' => '73']);
        $this->dos = Company::create(['nit' => '900000002', 'business_name' => 'Empresa Dos', 'municipality_code' => '73001', 'department_code' => '73']);
        Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => null]);
    }

    protected function tearDown(): void
    {
        CurrentCompany::set(null);
        parent::tearDown();
    }

    /** Usuario con membresías (id => [activa, vendedor]) y `users.company_id` = $companyId. */
    private function usuario(array $membresias, int $companyId, array $attrs = []): User
    {
        $user = User::factory()->create(['company_id' => $companyId, 'active' => true, 'is_seller' => false, ...$attrs]);
        CompanyUser::where('user_id', $user->id)->delete();
        foreach ($membresias as $id => [$activa, $vendedor]) {
            CompanyUser::create(['company_id' => $id, 'user_id' => $user->id, 'active' => $activa, 'is_seller' => $vendedor]);
        }

        return $user;
    }

    private function administradorEn(User $user, int $companyId): void
    {
        Teams::using($companyId, fn () => $user->assignRole(
            Role::query()->where('team_id', $companyId)->where('name', 'Administrador')->first()
                ?? Role::create(['name' => 'Administrador', 'guard_name' => 'web', 'team_id' => $companyId])
        ));
    }

    /** Sesión web de $user con $companyId activa sin pasar por el middleware (que alinearía `users.company_id`). */
    private function enSesion(User $user, int $companyId): void
    {
        $this->actingAs($user);
        session()->put(CurrentCompany::SESSION_KEY, $companyId);
    }

    public function test_scopes_in_company_y_sellers_in(): void
    {
        $vendedorAz = $this->usuario([$this->dos->id => [true, true], $this->uno->id => [true, false]], $this->uno->id);
        $inactivoAz = $this->usuario([$this->dos->id => [false, true]], $this->dos->id);
        $soloUno = $this->usuario([$this->uno->id => [true, true]], $this->dos->id, ['is_seller' => true]);

        $this->assertEqualsCanonicalizing([$vendedorAz->id], User::inCompany($this->dos->id)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$vendedorAz->id, $inactivoAz->id], User::inCompany($this->dos->id, false)->pluck('id')->all());
        $this->assertSame([$vendedorAz->id], User::sellersIn($this->dos->id)->pluck('id')->all());
        $this->assertSame([$soloUno->id], User::sellersIn($this->uno->id)->pluck('id')->all());
    }

    public function test_vendedores_se_listan_por_membresia(): void
    {
        $admin = $this->usuario([$this->dos->id => [true, false]], $this->dos->id);
        $this->administradorEn($admin, $this->dos->id);
        // Su última empresa usada es la uno, pero en la dos es vendedor activo.
        $vendedor = $this->usuario([$this->dos->id => [true, true], $this->uno->id => [true, false]], $this->uno->id, ['name' => 'Vendedora Dos']);
        // Tiene users.company_id = dos pero ya no es miembro de la dos.
        $exMiembro = $this->usuario([$this->uno->id => [true, false]], $this->dos->id, ['name' => 'Ya no está']);

        $this->actingAs($admin)->withSession([CurrentCompany::SESSION_KEY => $this->dos->id])
            ->get('/configuracion/usuarios')->assertOk()
            ->assertInertia(fn ($p) => $p->where('users.data', fn ($rows) => collect($rows)->contains(fn ($r) => $r['id'] === $vendedor->id && $r['is_seller'] === true)
                && ! collect($rows)->contains(fn ($r) => $r['id'] === $exMiembro->id)));

        $this->assertTrue(User::sellersIn($this->dos->id)->whereKey($vendedor->id)->exists());
        $this->assertFalse(User::sellersIn($this->uno->id)->whereKey($vendedor->id)->exists());
    }

    public function test_indicadores_usan_empresa_activa(): void
    {
        $user = $this->usuario([$this->uno->id => [true, false], $this->dos->id => [true, false]], $this->uno->id);
        $contact = DB::table('contacts')->insertGetId(['company_id' => $this->dos->id, 'identification' => '123', 'name' => 'Cliente', 'is_customer' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_documents')->insert(['company_id' => $this->dos->id, 'type' => 'FV', 'prefix' => 'FV', 'number' => 1, 'name' => 'FV-1', 'contact_id' => $contact,
            'date' => now()->toDateString(), 'status' => 'issued', 'subtotal' => 1000, 'discount' => 0, 'total' => 1000, 'balance' => 0,
            'created_at' => now(), 'updated_at' => now()]);
        $this->enSesion($user, $this->dos->id);

        request()->setUserResolver(fn () => $user);
        $response = app(IndicatorsController::class)->index(request());
        $props = (fn () => $this->props)->call($response);

        $this->assertEquals(1000, array_sum($props['ventas']['values']));
    }

    public function test_indicadores_muestran_anticipos_netos_por_tercero(): void
    {
        $user = $this->usuario([$this->dos->id => [true, false]], $this->dos->id);
        $cliente = DB::table('contacts')->insertGetId(['company_id' => $this->dos->id, 'identification' => '123', 'name' => 'Cliente', 'is_customer' => true, 'created_at' => now(), 'updated_at' => now()]);
        $otroCliente = DB::table('contacts')->insertGetId(['company_id' => $this->dos->id, 'identification' => '456', 'name' => 'Otro cliente', 'is_customer' => true, 'created_at' => now(), 'updated_at' => now()]);
        $proveedor = DB::table('contacts')->insertGetId(['company_id' => $this->dos->id, 'identification' => '789', 'name' => 'Proveedor', 'is_supplier' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['RC-1', $cliente, 1000], ['RC-2', $otroCliente, 500]] as [$name, $contactId, $total]) {
            DB::table('receipts')->insert([
                'company_id' => $this->dos->id, 'type' => 'RC', 'receipt_type' => 'AdvancePayment', 'number' => (int) substr($name, 3),
                'name' => $name, 'date' => now()->toDateString(), 'contact_id' => $contactId, 'total' => $total,
                'status' => 'issued', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('receipts')->insert([
            'company_id' => $this->dos->id, 'type' => 'RP', 'receipt_type' => 'AdvancePayment', 'number' => 1,
            'name' => 'RP-1', 'date' => now()->toDateString(), 'contact_id' => $proveedor, 'total' => 500,
            'status' => 'issued', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $advanceAccount = config('accounting.defaults.customer_advances');
        $supplierAdvanceAccount = config('accounting.defaults.supplier_advances');
        foreach ([
            [$cliente, '123', $advanceAccount, 1000, 1000],
            [$otroCliente, '456', $advanceAccount, 200, 500],
            [$otroCliente, '456', '28059999', 0, 9000],
            [$proveedor, '789', $supplierAdvanceAccount, 500, 200],
        ] as [$contactId, $identification, $accountCode, $debit, $credit]) {
            DB::table('ledger_lines')->insert([
                'company_id' => $this->dos->id, 'date' => now()->toDateString(), 'account_code' => $accountCode,
                'identification' => $identification, 'branch' => '0', 'contact_id' => $contactId,
                'document' => 'TEST-1', 'document_type' => 'CC', 'debit' => $debit, 'credit' => $credit,
                'source' => 'erp',
            ]);
        }
        DB::table('ledger_lines')->insert([
            'company_id' => $this->uno->id, 'date' => now()->toDateString(), 'account_code' => $advanceAccount,
            'identification' => '789', 'branch' => '0', 'document' => 'TEST-2', 'document_type' => 'CC',
            'debit' => 0, 'credit' => 10000, 'source' => 'erp',
        ]);
        $this->enSesion($user, $this->dos->id);
        DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', static fn (?string $date, ?string $format): ?string => $date ? substr($date, 0, 7) : null, 2);
        DB::connection()->getPdo()->sqliteCreateFunction('DATEDIFF', static fn (?string $first, ?string $second): ?int => $first && $second
            ? (int) ((strtotime($first) - strtotime($second)) / 86400) : null, 2);

        request()->setUserResolver(fn () => $user);
        $response = app(IndicatorsController::class)->index(request());
        $props = (fn () => $this->props)->call($response);
        $advance = collect($props['cartera'])->firstWhere('label', 'Anticipos');
        $supplierAdvance = collect($props['pagar'])->firstWhere('label', 'Anticipos');

        $this->assertSame(-300.0, $advance['value']);
        $this->assertSame(-300.0, $supplierAdvance['value']);
    }

    public function test_aprobadores_de_permisos_por_membresia(): void
    {
        $pide = $this->usuario([$this->dos->id => [true, false]], $this->dos->id);
        // Administrador de la empresa dos cuya última empresa usada es la uno.
        $admin = $this->usuario([$this->dos->id => [true, false], $this->uno->id => [true, false]], $this->uno->id, ['name' => 'Admin Dos']);
        $this->administradorEn($admin, $this->dos->id);
        // Administrador solo de la empresa uno aunque users.company_id diga la dos.
        $ajeno = $this->usuario([$this->uno->id => [true, false]], $this->dos->id, ['name' => 'Admin Uno']);
        $this->administradorEn($ajeno, $this->uno->id);
        $this->enSesion($pide, $this->dos->id);

        $admins = \App\Support\PermissionExplainer::explain($pide, 'ventas.crear')['admins'];

        $this->assertSame([$admin->id], array_column($admins, 'id'));
    }

    public function test_api_catalogo_lista_vendedores_por_membresia(): void
    {
        $dueno = $this->usuario([$this->dos->id => [true, false]], $this->dos->id);
        $this->administradorEn($dueno, $this->dos->id);
        $vendedor = $this->usuario([$this->dos->id => [true, true], $this->uno->id => [true, false]], $this->uno->id);
        $deUno = $this->usuario([$this->uno->id => [true, true]], $this->uno->id, ['is_seller' => true]);
        DB::table('app_settings')->insert(['company_id' => $this->dos->id, 'key' => 'api',
            'value' => json_encode(['enabled' => true, 'scopes' => 'Lectura', 'allowed_ips' => '']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('api_tokens')->insert(['company_id' => $this->dos->id, 'user_id' => $dueno->id, 'name' => 'prueba',
            'token' => hash('sha256', 'llave-dos'), 'created_at' => now(), 'updated_at' => now()]);

        $data = collect($this->withHeader('Authorization', 'Bearer llave-dos')->getJson('/api/v1/usuarios')->assertOk()->json('data'));

        $this->assertTrue($data->contains(fn ($u) => $u['id'] === $vendedor->id && $u['vendedor'] === true));
        $this->assertFalse($data->contains(fn ($u) => $u['id'] === $deUno->id));
    }
}
