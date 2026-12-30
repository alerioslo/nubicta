<?php

use App\Http\Controllers\Accounting\AccountController;
use App\Http\Controllers\Accounting\BudgetController;
use App\Http\Controllers\Accounting\ComplianceController;
use App\Http\Controllers\Accounting\FinanceReportController;
use App\Http\Controllers\Accounting\FixedAssetImportController;
use App\Http\Controllers\Accounting\JournalController;
use App\Http\Controllers\Accounting\LedgerController;
use App\Http\Controllers\Accounting\ProcessesController;
use App\Http\Controllers\Accounting\TaxReserveController;
use App\Http\Controllers\Accounting\VerificationController;
use App\Http\Controllers\ActiveCompanyController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\AssistController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Banks\BankController;
use App\Http\Controllers\Banks\ReconciliationController;
use App\Http\Controllers\Contacts\ContactController;
use App\Http\Controllers\Contacts\ContactImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentFormController;
use App\Http\Controllers\IndicatorsController;
use App\Http\Controllers\Inventory\CostingController;
use App\Http\Controllers\Inventory\InventoryLinesImportController;
use App\Http\Controllers\Inventory\ProductController;
use App\Http\Controllers\Inventory\ProductImportController;
use App\Http\Controllers\ModuleViewController;
use App\Http\Controllers\Payroll\ElectronicPayrollController;
use App\Http\Controllers\Payroll\PayrollController;
use App\Http\Controllers\Payroll\PayrollImportController;
use App\Http\Controllers\Payroll\PayrollRunController;
use App\Http\Controllers\PermissionRequestController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicDocumentController;
use App\Http\Controllers\Purchases\DianInboxController;
use App\Http\Controllers\Purchases\DianRuleTransferController;
use App\Http\Controllers\Purchases\DianSupplierMappingController;
use App\Http\Controllers\Purchases\PurchaseDocumentController;
use App\Http\Controllers\Purchases\RadianEventController;
use App\Http\Controllers\Purchases\XmlImportController;
use App\Http\Controllers\Reports\GenericReportController;
use App\Http\Controllers\Reports\MovementsController;
use App\Http\Controllers\Reports\ReportsController;
use App\Http\Controllers\Sales\CrmTaskController;
use App\Http\Controllers\Sales\MassSendController;
use App\Http\Controllers\Sales\PortfolioController;
use App\Http\Controllers\Sales\ReceiptController;
use App\Http\Controllers\Sales\RecurringInvoiceController;
use App\Http\Controllers\Sales\SalesDocumentController;
use App\Http\Controllers\Settings\AuditController;
use App\Http\Controllers\Settings\BackupController;
use App\Http\Controllers\Settings\CatalogController;
use App\Http\Controllers\Settings\CompanyController;
use App\Http\Controllers\Settings\DocumentClassController;
use App\Http\Controllers\Settings\ElectronicInvoicingController;
use App\Http\Controllers\Settings\GlobalSettingsController;
use App\Http\Controllers\Settings\NewCompanyController;
use App\Http\Controllers\Settings\OpeningBalanceController;
use App\Http\Controllers\Settings\PayrollSettingsController;
use App\Http\Controllers\Settings\RoleController;
use App\Http\Controllers\Settings\SettingsController;
use App\Http\Controllers\Settings\SettingsPageController;
use App\Http\Controllers\Settings\SuperadminController;
use App\Http\Controllers\Settings\TaxController;
use App\Http\Controllers\Settings\UserController;
use App\Http\Controllers\Settings\VoucherImportController;
use App\Models\Attachment;
use App\Models\ExpenseSupport;
use App\Reports\ReportRegistry;
use App\Services\Accounting\OpeningBalances;
use App\Services\Documents\DocumentLocator;
use App\Support\CurrentCompany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/documentos-firmados/{id}/imprimir', [DocumentController::class, 'signedPrint'])
    ->whereNumber('id')->middleware('signed')->name('documents.signed-print');
Route::get('/documento/{id}', PublicDocumentController::class)
    ->whereNumber('id')->middleware(['signed', 'throttle:60,1'])->name('documents.public');
Route::get('/nomina-firmada/{id}/imprimir', [ElectronicPayrollController::class, 'signedPrint'])
    ->whereNumber('id')->middleware('signed')->name('payroll.signed-print');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
    $pr = PasswordResetController::class;
    Route::get('/recuperar-contrasena', [$pr, 'request']);
    Route::post('/recuperar-contrasena', [$pr, 'send'])->middleware('throttle:5,1');
    Route::get('/restablecer-contrasena/{token}', [$pr, 'edit'])->name('password.reset');
    Route::post('/restablecer-contrasena', [$pr, 'update'])->middleware('throttle:5,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
    Route::post('/empresa-activa', [ActiveCompanyController::class, 'store'])->name('empresa-activa');

    // Mi perfil: cada persona cambia sus propios datos (son los mismos en todas sus empresas).
    Route::get('/mi-perfil', [ProfileController::class, 'edit']);
    Route::put('/mi-perfil', [ProfileController::class, 'update']);

    // "Pedir permiso": solicita al administrador que active un permiso. Sin can:, cualquier usuario puede pedir.
    // throttle evita que un usuario inunde de correos a los administradores.
    Route::post('/permisos/solicitar', [PermissionRequestController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/permisos/explicar', [PermissionRequestController::class, 'explain']);
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/inicio/indicadores', [IndicatorsController::class, 'index']);
    Route::get('/inicio/habilitaciones', [IndicatorsController::class, 'enablement']);

    // Crear empresas es una capacidad global exclusiva de superadmins.
    Route::middleware('can:superadmin')->group(function () {
        Route::get('/empresas/crear', [NewCompanyController::class, 'create'])->name('empresas.crear');
        Route::post('/empresas', [NewCompanyController::class, 'store'])->name('empresas.store');
    });

    Route::prefix('configuracion')->group(function () {
        Route::get('/', [SettingsController::class, 'index']);

        Route::middleware('can:superadmin')->group(function () {
            Route::get('/global', [GlobalSettingsController::class, 'index']);
            Route::put('/global/ia', [GlobalSettingsController::class, 'updateAi']);
            Route::get('/superadmins', [SuperadminController::class, 'index']);
            Route::post('/superadmins', [SuperadminController::class, 'store']);
            Route::delete('/superadmins/{user}', [SuperadminController::class, 'destroy'])->whereNumber('user');
        });

        Route::middleware('can:configuracion.empresa')->group(function () {
            Route::get('/empresa', [CompanyController::class, 'edit']);
            Route::post('/empresa', [CompanyController::class, 'update']);
        });
        Route::get('/municipios/{department}', [CompanyController::class, 'municipalities']);

        Route::prefix('facturacion-electronica')->middleware('can:configuracion.facturacion_electronica')->group(function () {
            Route::get('/', [ElectronicInvoicingController::class, 'edit']);
            Route::put('/software', [ElectronicInvoicingController::class, 'updateSoftware']);
            Route::post('/certificado', [ElectronicInvoicingController::class, 'uploadCertificate']);
            Route::post('/certificado/prueba', [ElectronicInvoicingController::class, 'testCertificate']);
            Route::delete('/certificado', [ElectronicInvoicingController::class, 'deleteCertificate']);
            Route::post('/probar-conexion', [ElectronicInvoicingController::class, 'testConnection']);
            Route::post('/rangos', [ElectronicInvoicingController::class, 'queryRanges']);
            Route::post('/rangos/aplicar', [ElectronicInvoicingController::class, 'applyRange']);
            Route::post('/set-pruebas/{scope}', [ElectronicInvoicingController::class, 'runTestSet']);
            Route::get('/set-pruebas/{scope}/estado', [ElectronicInvoicingController::class, 'testSetProgress']);
            Route::post('/produccion', [ElectronicInvoicingController::class, 'activateProduction']);
            Route::get('/envios/{transmission}', [ElectronicInvoicingController::class, 'transmission'])->whereNumber('transmission');
        });

        Route::get('/respaldos', [BackupController::class, 'index']);
        Route::post('/respaldos', [BackupController::class, 'store']);
        Route::post('/respaldos/restaurar', [BackupController::class, 'restore']);
        Route::get('/respaldos/{backup}/descargar', [BackupController::class, 'download']);
        Route::delete('/respaldos/{backup}', [BackupController::class, 'destroy']);
        Route::middleware('can:configuracion.usuarios')->group(function () {
            Route::get('/usuarios', [UserController::class, 'index']);
            Route::get('/usuarios/crear', [UserController::class, 'create']);
            // Límite: buscar correos no debe servir para recorrer las cuentas de otras empresas.
            Route::get('/usuarios/buscar', [UserController::class, 'lookup'])->middleware('throttle:30,1');
            Route::post('/usuarios', [UserController::class, 'store']);
            Route::get('/usuarios/{user}/editar', [UserController::class, 'edit']);
            Route::put('/usuarios/{user}', [UserController::class, 'update']);
            Route::delete('/usuarios/{user}', [UserController::class, 'destroy']);

            Route::get('/perfiles', [RoleController::class, 'index']);
            Route::get('/perfiles/crear', [RoleController::class, 'create']);
            Route::post('/perfiles', [RoleController::class, 'store']);
            Route::get('/perfiles/{role}/editar', [RoleController::class, 'edit'])->whereNumber('role');
            Route::put('/perfiles/{role}', [RoleController::class, 'update'])->whereNumber('role');
            Route::post('/perfiles/plantillas/{template}/personalizar', [RoleController::class, 'customize'])->whereNumber('template');
        });

        Route::get('/auditoria', [AuditController::class, 'index'])->middleware('can:configuracion.auditoria');

        Route::middleware('can:configuracion.parametros')->group(function () {
            Route::get('/nomina', [PayrollSettingsController::class, 'edit']);
            Route::put('/nomina', [PayrollSettingsController::class, 'update']);

            $pages = array_keys(config('settings_pages'));
            Route::get('/ajustes/{page}', [SettingsPageController::class, 'show'])->whereIn('page', $pages);
            Route::put('/ajustes/{page}', [SettingsPageController::class, 'update'])->whereIn('page', $pages);

            $kinds = array_keys(OpeningBalanceController::KINDS);
            Route::get('/saldos-iniciales/{kind}', [OpeningBalanceController::class, 'show'])->whereIn('kind', $kinds);
            Route::post('/saldos-iniciales/{kind}', [OpeningBalanceController::class, 'import'])->whereIn('kind', $kinds);
        });

        Route::middleware('can:configuracion.parametros')->group(function () {
            Route::get('/impuestos', [TaxController::class, 'index']);
            Route::post('/impuestos', [TaxController::class, 'store']);
            Route::put('/impuestos/{id}', [TaxController::class, 'update'])->whereNumber('id');
            Route::delete('/impuestos/{id}', [TaxController::class, 'destroy'])->whereNumber('id');

            $pi = PayrollImportController::class;
            $piKinds = array_keys(PayrollImportController::KINDS);
            Route::get('/nomina/importacion/{kind}', [$pi, 'show'])->whereIn('kind', $piKinds);
            Route::get('/nomina/importacion/{kind}/plantilla', [$pi, 'template'])->whereIn('kind', $piKinds);
            Route::post('/nomina/importacion/{kind}', [$pi, 'upload'])->whereIn('kind', $piKinds);
            Route::post('/nomina/importacion/{kind}/confirmar', [$pi, 'confirm'])->whereIn('kind', $piKinds);

            $vi = VoucherImportController::class;
            Route::get('/importacion-comprobantes', [$vi, 'show']);
            Route::get('/importacion-comprobantes/plantilla', [$vi, 'template']);
            Route::post('/importacion-comprobantes', [$vi, 'upload']);
            Route::post('/importacion-comprobantes/confirmar', [$vi, 'confirm']);

            $dc = DocumentClassController::class;
            $classes = array_keys(config('document_classes'));
            Route::get('/documentos/{class}', [$dc, 'index'])->whereIn('class', $classes);
            Route::get('/documentos/{class}/crear', [$dc, 'create'])->whereIn('class', $classes);
            Route::post('/documentos/{class}', [$dc, 'store'])->whereIn('class', $classes);
            Route::get('/documentos/{class}/{id}/editar', [$dc, 'edit'])->whereIn('class', $classes)->whereNumber('id');
            Route::get('/documentos/{class}/{id}/vista-previa', [$dc, 'preview'])->whereIn('class', $classes)->whereNumber('id');
            Route::put('/documentos/{class}/{id}', [$dc, 'update'])->whereIn('class', $classes)->whereNumber('id');
            Route::delete('/documentos/{class}/{id}', [$dc, 'destroy'])->whereIn('class', $classes)->whereNumber('id');

            $catalogs = array_keys(config('catalogs'));
            Route::get('/{catalog}', [CatalogController::class, 'index'])->whereIn('catalog', $catalogs);
            Route::get('/{catalog}/crear', [CatalogController::class, 'create'])->whereIn('catalog', $catalogs);
            Route::post('/{catalog}', [CatalogController::class, 'store'])->whereIn('catalog', $catalogs);
            Route::get('/{catalog}/{id}/editar', [CatalogController::class, 'edit'])->whereIn('catalog', $catalogs)->whereNumber('id');
            Route::put('/{catalog}/{id}', [CatalogController::class, 'update'])->whereIn('catalog', $catalogs)->whereNumber('id');
        });
    });

    Route::prefix('contabilidad/cuentas')->middleware('can:contabilidad.ver')->group(function () {
        Route::get('/', [AccountController::class, 'index']);
        Route::get('/excel', [AccountController::class, 'export']);
        Route::get('/buscar', [AccountController::class, 'search']);
        Route::get('/arbol', [AccountController::class, 'tree']);
        Route::get('/{account}', [AccountController::class, 'show'])->whereNumber('account');
        Route::get('/{account}/hijos', [AccountController::class, 'children'])->whereNumber('account');
        Route::post('/', [AccountController::class, 'store'])->middleware('can:contabilidad.crear');
        Route::put('/{account}', [AccountController::class, 'update'])->middleware('can:contabilidad.editar');
        Route::delete('/{account}', [AccountController::class, 'destroy'])->middleware('can:contabilidad.editar');
    });

    Route::prefix('terceros')->middleware('can:terceros.ver')->group(function () {
        Route::get('/', [ContactController::class, 'index']);
        Route::get('/excel', [ContactController::class, 'export'])->middleware('can:terceros.exportar');
        Route::get('/crear', [ContactController::class, 'create'])->middleware('can:terceros.crear');
        Route::post('/', [ContactController::class, 'store'])->middleware('can:terceros.crear');
        $ci = ContactImportController::class;
        $ciKinds = array_keys(ContactImportController::KINDS);
        Route::middleware('can:terceros.crear')->group(function () use ($ci, $ciKinds) {
            Route::get('/importar/{kind}', [$ci, 'show'])->whereIn('kind', $ciKinds);
            Route::get('/importar/{kind}/plantilla', [$ci, 'template'])->whereIn('kind', $ciKinds);
            Route::post('/importar/{kind}', [$ci, 'upload'])->whereIn('kind', $ciKinds);
            Route::post('/importar/{kind}/confirmar', [$ci, 'confirm'])->whereIn('kind', $ciKinds);
        });
        Route::get('/{contact}', [ContactController::class, 'show'])->whereNumber('contact');
        Route::get('/{contact}/editar', [ContactController::class, 'edit'])->whereNumber('contact');
        Route::put('/{contact}', [ContactController::class, 'update'])->whereNumber('contact')->middleware('can:terceros.editar');
    });

    Route::prefix('productos')->middleware('can:inventario.ver')->group(function () {
        Route::get('/', [ProductController::class, 'index']);
        Route::get('/excel', [ProductController::class, 'export'])->middleware('can:inventario.exportar');
        Route::get('/crear', [ProductController::class, 'create'])->middleware('can:inventario.crear');
        Route::post('/', [ProductController::class, 'store'])->middleware('can:inventario.crear');
        Route::get('/{product}', [ProductController::class, 'show'])->whereNumber('product');
        Route::get('/{product}/editar', [ProductController::class, 'edit'])->whereNumber('product');
        Route::put('/{product}', [ProductController::class, 'update'])->whereNumber('product')->middleware('can:inventario.editar');
        Route::get('/{product}/kardex', [ProductController::class, 'kardex'])->whereNumber('product')->middleware('can:inventario.ver_costos');
        Route::get('/siguiente-codigo/{line}', [ProductController::class, 'nextCode'])->whereNumber('line');
        Route::get('/combos', [ProductController::class, 'combos']);
        Route::post('/{product}/estado', [ProductController::class, 'toggle'])->whereNumber('product')->middleware('can:inventario.editar');
        Route::post('/{product}/eliminar', [ProductController::class, 'destroy'])->whereNumber('product')->middleware('can:inventario.editar');
        $import = ProductImportController::class;
        Route::middleware('can:inventario.crear')->group(function () use ($import) {
            Route::get('/importar', [$import, 'show']);
            Route::get('/importar/plantilla', [$import, 'template']);
            Route::get('/importar/existentes', [$import, 'existing']);
            Route::post('/importar', [$import, 'upload']);
            Route::post('/importar/confirmar', [$import, 'confirm']);
            $lines = InventoryLinesImportController::class;
            Route::get('/lineas-excel/{kind}/plantilla', [$lines, 'template'])->whereIn('kind', ['conteo', 'ajuste']);
            Route::post('/lineas-excel/{kind}', [$lines, 'parse'])->whereIn('kind', ['conteo', 'ajuste']);
        });
        $cost = CostingController::class;
        Route::post('/costeo/{year}/{month}', [$cost, 'run'])->whereNumber(['year', 'month'])->middleware('can:inventario.editar');
        Route::get('/costeo/{year}/{month}/excel', [$cost, 'excel'])->whereNumber(['year', 'month']);
    });

    Route::prefix('ventas')->middleware('can:ventas.ver')->group(function () {
        Route::get('/envio-masivo', [MassSendController::class, 'index']);
        Route::get('/envio-masivo/imprimir', [DocumentController::class, 'batch']);
        Route::post('/envio-masivo/enviar', [MassSendController::class, 'send']);

        $crm = CrmTaskController::class;
        Route::get('/seguimiento-comercial', [$crm, 'index']);
        Route::get('/seguimiento-comercial/crear', [$crm, 'create']);
        Route::post('/seguimiento-comercial', [$crm, 'store']);
        Route::get('/seguimiento-comercial/{task}/editar', [$crm, 'edit'])->whereNumber('task');
        Route::put('/seguimiento-comercial/{task}', [$crm, 'update'])->whereNumber('task');
        Route::post('/seguimiento-comercial/{task}/terminar', [$crm, 'toggle'])->whereNumber('task');
        Route::post('/seguimiento-comercial/{task}/eliminar', [$crm, 'destroy'])->whereNumber('task');

        $rec = RecurringInvoiceController::class;
        Route::get('/facturas-recurrentes', [$rec, 'index']);
        Route::get('/facturas-recurrentes/excel', [$rec, 'excel']);
        Route::middleware('can:ventas.crear')->group(function () use ($rec) {
            Route::get('/facturas-recurrentes/crear', [$rec, 'create']);
            Route::post('/facturas-recurrentes', [$rec, 'store']);
            Route::get('/facturas-recurrentes/{recurring}/editar', [$rec, 'edit'])->whereNumber('recurring');
            Route::put('/facturas-recurrentes/{recurring}', [$rec, 'update'])->whereNumber('recurring');
            Route::post('/facturas-recurrentes/{recurring}/estado', [$rec, 'toggle'])->whereNumber('recurring');
            Route::post('/facturas-recurrentes/{recurring}/generar', [$rec, 'generate'])->whereNumber('recurring');
            Route::post('/facturas-recurrentes/{recurring}/eliminar', [$rec, 'destroy'])->whereNumber('recurring');
        });
    });

    Route::prefix('contabilidad')->middleware('can:contabilidad.ver')->group(function () {
        $b = BudgetController::class;
        Route::get('/presupuesto', [$b, 'index']);
        Route::get('/presupuesto/{budget}', [$b, 'show'])->whereNumber('budget');
        Route::middleware('can:contabilidad.crear')->group(function () use ($b) {
            Route::get('/presupuesto/crear', [$b, 'create']);
            Route::post('/presupuesto', [$b, 'store']);
            Route::get('/presupuesto/{budget}/editar', [$b, 'edit'])->whereNumber('budget');
            Route::put('/presupuesto/{budget}', [$b, 'update'])->whereNumber('budget');
            Route::post('/presupuesto/{budget}/eliminar', [$b, 'destroy'])->whereNumber('budget');
        });

        $cc = ComplianceController::class;
        Route::get('/cumplimiento', [$cc, 'index']);
        Route::get('/cumplimiento/buscar-comprobantes', [$cc, 'searchDocuments']);
        Route::middleware('can:contabilidad.editar')->group(function () use ($cc) {
            Route::post('/cumplimiento/excluidos', [$cc, 'excludeDocument']);
            Route::delete('/cumplimiento/excluidos/{id}', [$cc, 'includeDocument'])->whereNumber('id');
            Route::post('/cumplimiento/generar', [$cc, 'generate']);
            Route::post('/cumplimiento', [$cc, 'store']);
            Route::put('/cumplimiento/{id}', [$cc, 'update'])->whereNumber('id');
            Route::delete('/cumplimiento/{id}', [$cc, 'destroy'])->whereNumber('id');
        });
        $trc = TaxReserveController::class;
        Route::get('/reserva-impuestos', [$trc, 'index']);
        Route::post('/reserva-impuestos/ajustes', [$trc, 'settings'])->middleware('can:configuracion.empresa');
        Route::post('/reserva-impuestos/separar', [$trc, 'separate'])->middleware('can:bancos.crear');
        $fr = FinanceReportController::class;
        Route::get('/margen-productos', [$fr, 'margins']);
        Route::get('/flujo-caja', [$fr, 'cashFlow']);

        $pc = ProcessesController::class;
        Route::get('/comprobantes-favoritos', [$pc, 'favorites']);
        Route::get('/medios-magneticos', [$pc, 'exogenous']);
        Route::get('/medios-municipales', [$pc, 'municipal']);
        Route::get('/certificados-retencion', [$pc, 'certificates']);
        Route::middleware('can:contabilidad.crear')->group(function () use ($pc) {
            Route::get('/cierre-anio', [$pc, 'yearCloses']);
            Route::get('/cierre-anio/crear', [$pc, 'yearClose']);
            Route::post('/cierre-anio', [$pc, 'yearCloseStore']);
            Route::post('/cierre-anio/{entry}/borrar', [$pc, 'yearCloseDelete'])->whereNumber('entry');
            Route::get('/cierre-impuestos', [$pc, 'taxClose']);
            Route::post('/cierre-impuestos', [$pc, 'taxCloseStore']);
            Route::get('/diferencia-cambio', [$pc, 'exchange']);
            Route::get('/diferencia-cambio/revisar', [$pc, 'exchangeReview']);
            Route::post('/diferencia-cambio', [$pc, 'exchangeStore']);
        });
        Route::middleware('can:contabilidad.anular')->group(function () use ($pc) {
            Route::get('/borrado-masivo', [$pc, 'massDelete']);
            Route::post('/borrado-masivo', [$pc, 'massDeleteStore']);
        });

        $vc = VerificationController::class;
        Route::get('/verifica-documentos', [$vc, 'index']);
        Route::get('/verifica-documentos/excel', [$vc, 'excel']);
        Route::post('/verifica-documentos', [$vc, 'store'])->middleware('can:contabilidad.cerrar_periodo');

        $ob = App\Http\Controllers\Accounting\OpeningBalanceController::class;
        $obKinds = array_keys(OpeningBalances::KINDS);
        Route::middleware('can:contabilidad.crear')->group(function () use ($ob, $obKinds) {
            Route::get('/saldos-iniciales/{kind}', [$ob, 'create'])->whereIn('kind', $obKinds);
            Route::post('/saldos-iniciales/{kind}', [$ob, 'store'])->whereIn('kind', $obKinds);
            Route::get('/saldos-iniciales/{kind}/plantilla', [$ob, 'template'])->whereIn('kind', $obKinds);
            Route::post('/saldos-iniciales/{kind}/excel', [$ob, 'excel'])->whereIn('kind', $obKinds);
        });

        $fa = FixedAssetImportController::class;
        Route::middleware('can:contabilidad.crear')->group(function () use ($fa) {
            Route::get('/activos-fijos/importar', [$fa, 'show']);
            Route::get('/activos-fijos/importar/plantilla', [$fa, 'template']);
            Route::post('/activos-fijos/importar', [$fa, 'upload']);
            Route::post('/activos-fijos/importar/confirmar', [$fa, 'confirm']);
        });
    });

    Route::get('/ventas', [SalesDocumentController::class, 'index'])->middleware('can:ventas.ver');
    Route::get('/ventas/recaudos', [ReceiptController::class, 'cashReceipts'])->middleware('can:ventas.ver');
    Route::get('/compras', [PurchaseDocumentController::class, 'index'])->middleware('can:compras.ver');
    Route::get('/compras/pagos', [ReceiptController::class, 'paymentReceipts'])->middleware('can:compras.ver');
    Route::middleware('can:contabilidad.ver')->group(function () {
        Route::get('/contabilidad/comprobantes', [JournalController::class, 'index']);
        Route::get('/contabilidad/comprobantes/{journal}', [JournalController::class, 'show'])->whereNumber('journal');
        Route::get('/contabilidad/libro-auxiliar', [LedgerController::class, 'auxiliary']);
        Route::get('/contabilidad/balance-prueba', [LedgerController::class, 'trialBalance']);
        Route::get('/contabilidad/libro-mayor', [LedgerController::class, 'generalLedger']);
        Route::get('/contabilidad/libro-diario', [LedgerController::class, 'journalBook']);
        Route::get('/contabilidad/situacion-financiera', [LedgerController::class, 'financialPosition']);
        Route::get('/contabilidad/estado-resultados', [LedgerController::class, 'incomeStatement']);
    });

    Route::get('/reportes', [ReportsController::class, 'index'])->middleware('can:reportes.ver');
    Route::get('/reportes/{slug}', [GenericReportController::class, 'show'])
        ->whereIn('slug', array_keys(ReportRegistry::all()))->middleware('can:reportes.ver');
    Route::get('/bancos', [BankController::class, 'index'])->middleware('can:bancos.ver');
    Route::get('/bancos/excel', [BankController::class, 'excel'])->middleware('can:bancos.ver');
    Route::prefix('bancos/conciliacion')->group(function () {
        $c = ReconciliationController::class;
        Route::get('/', [$c, 'index'])->middleware('can:bancos.ver');
        Route::post('/importar', [$c, 'import'])->middleware('can:bancos.crear');
        Route::get('/diagnostico-ia/{diagnostic}', [$c, 'downloadAiDiagnostic'])
            ->whereUuid('diagnostic')->middleware('can:bancos.crear')->name('bancos.conciliacion.ai-diagnostics.download');
        Route::get('/diagnostico-ia/{diagnostic}/pagina/{page}', [$c, 'downloadAiDiagnosticImage'])
            ->whereUuid('diagnostic')->whereNumber('page')->middleware('can:bancos.crear')->name('bancos.conciliacion.ai-diagnostics.images.download');
        Route::get('/diagnostico-ia/{diagnostic}/excel', [$c, 'downloadAiTransactionsExcel'])
            ->whereUuid('diagnostic')->middleware('can:bancos.crear')->name('bancos.conciliacion.ai-transactions-excel.download');
        Route::post('/auto', [$c, 'auto'])->middleware('can:bancos.editar');
        Route::post('/cruzar', [$c, 'match'])->middleware('can:bancos.editar');
        Route::post('/descruzar', [$c, 'unmatch'])->middleware('can:bancos.editar');
        Route::post('/contabilizar', [$c, 'post'])->middleware('can:bancos.crear');
        Route::delete('/extracto/{statement}', [$c, 'destroy'])->whereNumber('statement')->middleware('can:bancos.anular');
    });
    Route::prefix('nomina')->middleware('can:nomina.ver')->group(function () {
        Route::get('/', [PayrollController::class, 'runs']);
        Route::get('/empleados', [PayrollController::class, 'employees']);
        Route::get('/documentos', [PayrollController::class, 'documents']);
        $ne = ElectronicPayrollController::class;
        Route::post('/documentos/generar', [$ne, 'generate'])->middleware('can:nomina.liquidar');
        Route::post('/documentos/enviar', [$ne, 'send'])->middleware('can:nomina.liquidar');
        Route::get('/documentos/{id}', [$ne, 'show'])->whereNumber('id');
        Route::get('/documentos/{id}/xml', [$ne, 'xml'])->whereNumber('id');
        Route::post('/documentos/{id}/ajuste', [$ne, 'adjust'])->whereNumber('id')->middleware('can:nomina.liquidar');
        Route::delete('/documentos/{id}', [$ne, 'destroy'])->whereNumber('id')->middleware('can:nomina.liquidar');
        Route::get('/documentos/excel', [$ne, 'excel']);
        Route::get('/documentos/{id}/pdf', [$ne, 'pdf'])->whereNumber('id');
        Route::post('/documentos/correo', [$ne, 'mail'])->middleware('can:nomina.liquidar');
        Route::put('/documentos/{id}/correo', [$ne, 'updateEmail'])->whereNumber('id')->middleware('can:nomina.liquidar');
        Route::put('/documentos/configuracion', [$ne, 'updateConfig'])->middleware('can:nomina.liquidar');

        $p = PayrollRunController::class;
        Route::get('/crear', [$p, 'create'])->middleware('can:nomina.crear');
        Route::post('/', [$p, 'store'])->middleware('can:nomina.crear');
        Route::get('/pila', [$p, 'pila']);
        Route::get('/pila/descargar', [$p, 'pilaExport']);
        Route::get('/pila/csv', [$p, 'pilaExport']);
        Route::get('/vacaciones', [$p, 'vacations']);
        Route::get('/certificado-ingresos', [$p, 'certificate']);
        Route::post('/empleados', [$p, 'storeEmployee'])->middleware('can:nomina.crear');
        Route::get('/empleados/{employee}/editar', [$p, 'editEmployee'])->whereNumber('employee')->middleware('can:nomina.editar');
        Route::put('/empleados/{employee}', [$p, 'updateEmployee'])->whereNumber('employee')->middleware('can:nomina.editar');
        Route::prefix('{run}')->whereNumber('run')->group(function () use ($p) {
            Route::get('/', [$p, 'show']);
            Route::get('/colilla/{doc}', [$p, 'payslip'])->whereNumber('doc');
            Route::post('/novedades', [$p, 'novelty'])->middleware('can:nomina.editar');
            Route::delete('/novedades/{novelty}', [$p, 'removeNovelty'])->whereNumber('novelty')->middleware('can:nomina.editar');
            Route::post('/calcular', [$p, 'recalculate'])->middleware('can:nomina.editar');
            Route::post('/contabilizar', [$p, 'post'])->middleware('can:nomina.liquidar');
            Route::post('/pagar', [$p, 'pay'])->middleware('can:nomina.liquidar');
            Route::post('/reabrir', [$p, 'reopen'])->middleware('can:nomina.liquidar');
            Route::delete('/', [$p, 'destroy'])->middleware('can:nomina.editar');
        });
    });

    Route::prefix('movimientos')->middleware('can:movimientos.ver')->group(function () {
        Route::get('/', [MovementsController::class, 'index']);
        Route::get('/excel', [MovementsController::class, 'export'])->middleware('can:movimientos.exportar');
    });

    Route::get('/ayuda', [AssistController::class, 'help']);
    Route::prefix('api')->group(function () {
        Route::get('/buscar-global', [AssistController::class, 'search']);
        Route::get('/notificaciones', [AssistController::class, 'notifications']);
        Route::get('/cuentas', [LookupController::class, 'accounts']);
        Route::get('/municipios', [LookupController::class, 'municipalities']);
        Route::get('/terceros', [ContactController::class, 'search']);
        Route::get('/terceros/dv', [ContactController::class, 'dv']);
        Route::get('/productos', [ProductController::class, 'search']);
        Route::get('/buscar/terceros', [LookupController::class, 'contacts']);
        Route::get('/buscar/productos', [LookupController::class, 'products']);
        Route::get('/buscar/documentos', [LookupController::class, 'documents']);
        Route::get('/buscar/pendientes', [LookupController::class, 'pending']);
        Route::get('/buscar/anticipos', [LookupController::class, 'advances']);
        Route::get('/buscar/activos', [LookupController::class, 'fixedAssets']);
        Route::get('/buscar/documentos/{id}/items', [LookupController::class, 'documentItems'])->whereNumber('id');
        Route::get('/buscar/documentos/{id}/encabezado', [LookupController::class, 'documentHeader'])->whereNumber('id');
    });

    Route::prefix('documentos/{kind}/{id}')->whereIn('kind', array_keys(DocumentLocator::KINDS))->whereNumber('id')->group(function () {
        Route::get('/', [DocumentController::class, 'show']);
        Route::post('/anular', [DocumentController::class, 'annul']);
        Route::post('/eliminar', [DocumentController::class, 'destroy']);
        Route::get('/xml', [DocumentController::class, 'xml']);
        Route::get('/imprimir', [DocumentController::class, 'print']);
        Route::post('/favorito', [DocumentController::class, 'favorite']);
        Route::post('/estado', [DocumentController::class, 'quoteStatus']);
        Route::post('/correo', [DocumentController::class, 'mail']);
        Route::post('/dian', [DocumentController::class, 'resendDian']);
        Route::post('/actualizar-dian', [DocumentController::class, 'refreshDian']);
        Route::post('/enlace', [DocumentController::class, 'shareLink']);
        Route::post('/cobranza', [DocumentController::class, 'collection']);
        Route::post('/adjuntos', [DocumentController::class, 'attach']);
        Route::get('/editar', [DocumentFormController::class, 'edit']);
        Route::post('/editar', [DocumentFormController::class, 'update']);
    });

    Route::get('/adjuntos/{id}', function (int $id) {
        $file = Attachment::findOrFail($id);
        if ($owner = $file->attachable) {
            Gate::authorize(DocumentLocator::module($owner).'.ver');
        }

        return Storage::disk('local')->download($file->path, $file->name);
    })->whereNumber('id');

    Route::get('/bandeja-dian', [DianInboxController::class, 'index']);
    Route::post('/bandeja-dian/sincronizar', [DianInboxController::class, 'sync']);
    Route::post('/bandeja-dian/subir-archivo', [DianInboxController::class, 'uploadDocument']);
    Route::post('/bandeja-dian/preprocesar-masiva', [DianInboxController::class, 'preprocessMass'])->middleware('can:compras.crear');
    Route::post('/bandeja-dian/causar-masiva', [DianInboxController::class, 'causeMass'])->middleware('can:compras.crear');
    Route::post('/bandeja-dian/{id}/exclusion-masiva', [DianInboxController::class, 'excludeFromMass'])->whereNumber('id')->middleware('can:compras.crear');
    Route::get('/bandeja-dian/{id}/xml', [DianInboxController::class, 'xml'])->whereNumber('id')->middleware('can:compras.ver');
    Route::get('/bandeja-dian/ventas/{id}/xml', [DianInboxController::class, 'salesXml'])->whereNumber('id')->middleware('can:ventas.ver');
    Route::get('/bandeja-dian/ventas/{id}/causar', [\App\Http\Controllers\Sales\DianSalesCausationController::class, 'create'])->whereNumber('id')->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::post('/bandeja-dian/ventas/{id}/causar', [\App\Http\Controllers\Sales\DianSalesCausationController::class, 'store'])->whereNumber('id')->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::post('/bandeja-dian/ventas/preprocesar-masiva', [\App\Http\Controllers\Sales\DianSalesMassController::class, 'preprocess'])->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::post('/bandeja-dian/ventas/causar-masiva', [\App\Http\Controllers\Sales\DianSalesMassController::class, 'cause'])->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::post('/bandeja-dian/ventas/{id}/exclusion-masiva', [\App\Http\Controllers\Sales\DianSalesMassController::class, 'exclude'])->whereNumber('id')->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::get('/bandeja-dian/reglas', [DianSupplierMappingController::class, 'index']);
    Route::get('/bandeja-dian/reglas/exportar', [DianRuleTransferController::class, 'export'])
        ->middleware(['can:compras.ver', 'can:ventas.ver', 'can:compras.crear', 'can:ventas.crear']);
    Route::post('/bandeja-dian/reglas/importar', [DianRuleTransferController::class, 'import'])
        ->middleware(['can:compras.ver', 'can:ventas.ver', 'can:compras.crear', 'can:ventas.crear']);
    Route::get('/bandeja-dian/reglas/clientes', [\App\Http\Controllers\Sales\DianCustomerRuleController::class, 'customers'])->middleware('can:ventas.ver');
    Route::get('/bandeja-dian/reglas/items-venta', [\App\Http\Controllers\Sales\DianCustomerRuleController::class, 'items'])->middleware('can:ventas.ver');
    Route::get('/bandeja-dian/reglas/pagos-venta', [\App\Http\Controllers\Sales\DianCustomerRuleController::class, 'paymentMethods'])->middleware('can:ventas.ver');
    Route::post('/bandeja-dian/reglas/clientes', [\App\Http\Controllers\Sales\DianCustomerRuleController::class, 'saveRule'])->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::delete('/bandeja-dian/reglas/clientes/{id}', [\App\Http\Controllers\Sales\DianCustomerRuleController::class, 'deleteRule'])->whereNumber('id')->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::post('/bandeja-dian/reglas/pagos-venta', [\App\Http\Controllers\Sales\DianCustomerRuleController::class, 'savePayment'])->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::post('/bandeja-dian/reglas/pagos-venta/confirmacion-masiva', [\App\Http\Controllers\Sales\DianCustomerRuleController::class, 'paymentMassAssignmentChallenge'])->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::delete('/bandeja-dian/reglas/pagos-venta/{id}', [\App\Http\Controllers\Sales\DianCustomerRuleController::class, 'deletePayment'])->whereNumber('id')->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::post('/bandeja-dian/reglas/productos-venta', [\App\Http\Controllers\Sales\DianProductMappingController::class, 'save'])->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::delete('/bandeja-dian/reglas/productos-venta/{id}', [\App\Http\Controllers\Sales\DianProductMappingController::class, 'destroy'])->whereNumber('id')->middleware(['can:ventas.ver', 'can:ventas.crear']);
    Route::get('/bandeja-dian/reglas/proveedores', [DianSupplierMappingController::class, 'suppliers'])->middleware('can:compras.ver');
    Route::get('/bandeja-dian/reglas/items', [DianSupplierMappingController::class, 'items'])->middleware('can:compras.ver');
    Route::get('/bandeja-dian/reglas/formas-pago', [DianSupplierMappingController::class, 'paymentMethods'])->middleware('can:compras.ver');
    Route::post('/bandeja-dian/reglas/confirmacion-masiva', [DianSupplierMappingController::class, 'massAssignmentChallenge'])->middleware('can:compras.crear');
    Route::post('/bandeja-dian/reglas', [DianSupplierMappingController::class, 'saveRule'])->middleware('can:compras.crear');
    Route::put('/bandeja-dian/reglas/{id}', [DianSupplierMappingController::class, 'saveRule'])->whereNumber('id')->middleware('can:compras.crear');
    Route::delete('/bandeja-dian/reglas/{id}', [DianSupplierMappingController::class, 'deleteRule'])->whereNumber('id')->middleware('can:compras.crear');
    Route::post('/bandeja-dian/reglas/forma-pago', [DianSupplierMappingController::class, 'savePayment'])->middleware('can:compras.crear');
    Route::delete('/bandeja-dian/reglas/formas-pago/{id}', [DianSupplierMappingController::class, 'deletePayment'])->whereNumber('id')->middleware('can:compras.crear');
    Route::get('/compras/soporte-legalizar', [ModuleViewController::class, 'supportsPage'])->middleware('can:compras.ver');
    Route::get('/compras/soporte-legalizar/excel', [ModuleViewController::class, 'supportsExcel'])->middleware('can:compras.ver');
    Route::post('/compras/soporte-legalizar', function (Request $request) {
        $request->validate(['file' => ['required', 'file', 'max:10240']], ['file.required' => 'Selecciona el archivo del soporte', 'file.max' => 'El soporte no puede superar 10 MB']);
        $file = $request->file('file');
        ExpenseSupport::create([
            'user_id' => auth()->id(), 'name' => mb_substr($file->getClientOriginalName(), 0, 255), 'size' => $file->getSize(),
            'path' => $file->store('soportes/'.CurrentCompany::id(), 'local'),
        ]);

        return back()->with('success', 'Se cargó el soporte. Pulsa Causar para registrarlo como factura de compra.');
    })->middleware('can:compras.crear');
    Route::get('/compras/soporte-legalizar/{id}', function (int $id) {
        $s = ExpenseSupport::query()->findOrFail($id);

        return Storage::disk('local')->download($s->path, $s->name);
    })->whereNumber('id')->middleware('can:compras.ver');
    Route::post('/compras/soporte-legalizar/{id}/eliminar', function (int $id) {
        ExpenseSupport::query()->where('status', 'Sin causar')->findOrFail($id)->delete();

        return back()->with('success', 'Se eliminó el soporte.');
    })->whereNumber('id')->middleware('can:compras.crear');
    Route::prefix('compras/registro-eventos')->group(function () {
        $r = RadianEventController::class;
        Route::get('/', [$r, 'index'])->middleware('can:compras.ver');
        Route::post('/', [$r, 'store'])->middleware('can:compras.crear');
        Route::post('/{id}/mercancia', [$r, 'goods'])->whereNumber('id')->middleware('can:compras.crear');
        Route::post('/{id}/aceptar', [$r, 'accept'])->whereNumber('id')->middleware('can:compras.crear');
        Route::post('/{id}/reclamo', [$r, 'claim'])->whereNumber('id')->middleware('can:compras.crear');
        Route::delete('/{id}', [$r, 'destroy'])->whereNumber('id')->middleware('can:compras.crear');
        Route::get('/{id}/xml/{index}', [$r, 'xml'])->whereNumber(['id', 'index'])->middleware('can:compras.ver');
    });
    Route::get('/compras/importar-xml', [XmlImportController::class, 'create'])->middleware('can:compras.crear');
    Route::post('/compras/importar-xml', [XmlImportController::class, 'store'])->middleware('can:compras.crear');
    Route::post('/compras/importar-xml/{id}/vincular-ia', [XmlImportController::class, 'match'])->whereNumber('id')->middleware('can:compras.crear');

    foreach (DocumentFormController::FORMS as $uri => $form) {
        Route::get($uri, [DocumentFormController::class, 'create'])->middleware("can:{$form['perm']}")->defaults('form', $uri);
        Route::post($uri, [DocumentFormController::class, 'store'])->middleware("can:{$form['perm']}")->defaults('form', $uri);
    }

    Route::redirect('/contabilidad', '/contabilidad/cuentas');
    Route::get('/ventas/clientes', [PortfolioController::class, 'customers'])->middleware('can:ventas.ver');
    Route::get('/ventas/clientes/{contact}', [PortfolioController::class, 'customerStatement'])->whereNumber('contact')->middleware('can:ventas.ver');
    Route::post('/ventas/clientes/{contact}/enviar', [PortfolioController::class, 'sendStatement'])->whereNumber('contact')->middleware('can:ventas.ver');
    Route::get('/compras/proveedores', [PortfolioController::class, 'suppliers'])->middleware('can:compras.ver');
    Route::get('/compras/proveedores/{contact}', [PortfolioController::class, 'supplierStatement'])->whereNumber('contact')->middleware('can:compras.ver');

    foreach (ModuleViewController::processRoutes() as $uri) {
        Route::get('/'.$uri, [ModuleViewController::class, 'processes'])->middleware('can:'.explode('/', $uri)[0].'.ver');
    }
    Route::get('/productos/documentos/excel', [ModuleViewController::class, 'excel'])->middleware('can:inventario.ver_costos');
    Route::get('/ventas/remisiones/excel', [ModuleViewController::class, 'excel'])->middleware('can:ventas.ver');
    Route::get('/ventas/cotizaciones/excel', [ModuleViewController::class, 'excel'])->middleware('can:ventas.ver');
    foreach (ModuleViewController::routes() as $uri) {
        Route::get('/'.$uri, [ModuleViewController::class, 'show'])
            ->middleware('can:'.(['bandeja-dian' => 'compras', 'productos' => 'inventario'][explode('/', $uri)[0]] ?? explode('/', $uri)[0]).'.ver');
    }
});
