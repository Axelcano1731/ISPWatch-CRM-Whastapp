<?php

namespace Tests\Feature;

use App\Models\BillingNotificationLog;
use App\Models\Template;
use App\Models\Tenant;
use App\Models\TenantNotificationRoute;
use App\Services\Ispwatch\IspwatchPaymentLinks;
use App\Services\Ispwatch\IspwatchRepository;
use App\Services\Notifications\EventCatalog;
use App\Services\WhatsAppService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * `{{link_pago}}` en los avisos de facturación (KAN-155).
 *
 * El link lo crea y lo arma ispwatch: Converza lo pide a la API de socios
 * (`/api/v1/partner/invoices`, campo `payment_url`). Lo que se prueba:
 *
 * 1. Que el cliente de la API junte un link por cliente, recorra las páginas,
 *    guarde la respuesta buena y NO guarde un error.
 * 2. Que un aviso cuya plantilla lleva el link salga con el link del cliente, y
 *    que sin link NO salga: Meta rechaza el parámetro vacío y un «paga aquí» sin
 *    link confunde. Queda en la bitácora con el motivo.
 * 3. Que una plantilla sin `{{link_pago}}` no le pregunte nada a ispwatch.
 */
class LinkDePagoEnAvisosTest extends TestCase
{
    private const API = 'https://ispwatch.test';

    private const ISP_TENANT = 77;

    private Tenant $tenant;

    /** @var array<int, array{to: string, params: array}> */
    private array $enviados = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['billing_notification_logs', 'tenant_notification_routes', 'templates', 'messages', 'conversations', 'contacts', 'tenants'] as $tabla) {
            Schema::dropIfExists($tabla);
        }

        Schema::create('tenants', function (Blueprint $t) {
            $t->id();
            $t->string('slug')->nullable();
            $t->string('name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('ispwatch_tenant_id')->nullable();
            $t->text('ispwatch_api_token')->nullable();
            $t->boolean('billing_notify_enabled')->default(true);
            $t->string('wa_phone_number_id')->nullable();
            $t->text('wa_access_token')->nullable();
            $t->timestamps();
        });
        Schema::create('templates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('name');
            $t->string('language')->nullable();
            $t->string('event_key')->nullable();
            $t->text('body')->nullable();
            $t->string('status')->default('approved');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('tenant_notification_routes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->string('event_key');
            $t->unsignedBigInteger('template_id')->nullable();
            $t->boolean('enabled')->default(true);
            $t->timestamps();
        });
        Schema::create('billing_notification_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('ispwatch_tenant_id')->nullable();
            $t->unsignedBigInteger('ispwatch_customer_id')->nullable();
            $t->unsignedBigInteger('ispwatch_ref_id')->nullable();
            $t->string('kind');
            $t->string('customer_name')->nullable();
            $t->string('phone')->nullable();
            $t->unsignedBigInteger('ispwatch_invoice_id')->nullable();
            $t->string('invoice_number')->nullable();
            $t->unsignedBigInteger('billing_id')->nullable();
            $t->string('router_name')->nullable();
            $t->string('cycle_key')->nullable();
            $t->string('channel')->nullable();
            $t->string('template')->nullable();
            $t->string('status');
            $t->text('reason')->nullable();
            $t->string('wa_message_id')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });
        Schema::create('contacts', function (Blueprint $t) {
            $t->id();
            $t->string('phone')->nullable();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->timestamps();
        });
        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contact_id');
            $t->string('status')->default('open');
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->timestamps();
        });
        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversation_id');
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->text('body')->nullable();
            $t->string('status')->nullable();
            $t->string('type')->nullable();
            $t->string('wa_message_id')->nullable();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->timestamps();
        });

        config()->set('services.ispwatch_api.url', self::API);
        config()->set('services.whatsapp.billing_notify_gap_ms', 0);

        $this->tenant = Tenant::create([
            'slug' => 'isp', 'name' => 'Mi ISP', 'is_active' => true,
            'ispwatch_tenant_id' => self::ISP_TENANT,
            'wa_phone_number_id' => '123', 'wa_access_token' => 'meta-token',
            'billing_notify_enabled' => true,
        ]);
        $this->tenant->forceFill(['ispwatch_api_token' => 'llave-isp'])->save();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant');
        parent::tearDown();
    }

    // ─── Cliente de la API ──────────────────────────────────────────────────

    /** @param array<int, array{0: ?int, 1: ?string}> $facturas [customer_id, payment_url] */
    private function pagina(array $facturas, int $page = 1, int $lastPage = 1): array
    {
        return [
            'data' => array_map(fn ($f) => ['id' => random_int(1, 99999), 'customer_id' => $f[0], 'payment_url' => $f[1]], $facturas),
            'meta' => ['page' => $page, 'per_page' => 100, 'total' => count($facturas), 'last_page' => $lastPage],
        ];
    }

    public function test_junta_un_link_por_cliente_recorriendo_todas_las_paginas(): void
    {
        Http::fake([
            self::API . '/api/v1/partner/invoices*' => Http::sequence()
                ->push($this->pagina([[10, 'https://isp.test/pagar/aaa'], [11, null]], 1, 2))
                ->push($this->pagina([[12, 'https://isp.test/pagar/ccc'], [10, 'https://isp.test/pagar/aaa'], [null, null]], 2, 2)),
        ]);

        $links = app(IspwatchPaymentLinks::class)->forCycle($this->tenant, '2026-12-01', '2026-12-31');

        $this->assertNull($links['error']);
        $this->assertSame([10 => 'https://isp.test/pagar/aaa', 12 => 'https://isp.test/pagar/ccc'], $links['urls']);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer llave-isp')
            && str_contains($r->url(), 'from=2026-12-01')
            && str_contains($r->url(), 'to=2026-12-31'));
    }

    public function test_guarda_la_respuesta_buena_y_no_vuelve_a_preguntar_en_la_misma_corrida_de_minutos(): void
    {
        Http::fake([self::API . '/*' => Http::response($this->pagina([[10, 'https://isp.test/pagar/aaa']]))]);

        $api = app(IspwatchPaymentLinks::class);
        $api->forCycle($this->tenant, '2026-12-01', '2026-12-31');
        $otra = $api->forCycle($this->tenant, '2026-12-01', '2026-12-31');

        $this->assertSame([10 => 'https://isp.test/pagar/aaa'], $otra['urls']);
        Http::assertSentCount(1);
    }

    public function test_un_error_no_se_guarda_y_dice_si_se_arregla_solo(): void
    {
        Http::fake([self::API . '/*' => Http::sequence()
            ->push([], 503)
            ->push(['message' => 'sin permiso'], 403)
            ->push($this->pagina([[10, 'https://isp.test/pagar/aaa']])),
        ]);

        $api = app(IspwatchPaymentLinks::class);

        $caida = $api->forCycle($this->tenant, '2026-12-01', '2026-12-31');
        $this->assertTrue($caida['transient']);
        $this->assertNotNull($caida['error']);

        $permiso = $api->forCycle($this->tenant, '2026-12-01', '2026-12-31');
        $this->assertFalse($permiso['transient']);
        $this->assertStringContainsString('read:billing', $permiso['error']);

        $this->assertSame([10 => 'https://isp.test/pagar/aaa'], $api->forCycle($this->tenant, '2026-12-01', '2026-12-31')['urls']);
    }

    public function test_sin_credencial_no_llama_a_ispwatch(): void
    {
        Http::fake();
        $this->tenant->forceFill(['ispwatch_api_token' => null])->save();

        $links = app(IspwatchPaymentLinks::class)->forCycle($this->tenant->fresh(), '2026-12-01', '2026-12-31');

        $this->assertNotNull($links['error']);
        $this->assertFalse($links['transient']);
        Http::assertNothingSent();
    }

    // ─── Catálogo ───────────────────────────────────────────────────────────

    public function test_los_tres_avisos_de_facturacion_ofrecen_link_pago_y_toma_el_de_la_fila(): void
    {
        foreach (['invoice_created', 'payment_reminder', 'service_suspension'] as $evento) {
            $this->assertContains('link_pago', EventCatalog::variableNames($evento), $evento);

            $valores = EventCatalog::resolveValues($evento, $this->fila() + ['payment_url' => 'https://isp.test/pagar/aaa'], $this->tenant);
            $this->assertSame('https://isp.test/pagar/aaa', $valores['link_pago'], $evento);
        }

        $this->assertNotContains('link_pago', EventCatalog::variableNames('payment_registered'));
    }

    // ─── El aviso ───────────────────────────────────────────────────────────

    private function fila(int $cliente = 10, string $tel = '3001234567'): array
    {
        return [
            'customer_user_id' => $cliente, 'phone' => $tel, 'customer_name' => 'Juan Pérez',
            'invoice_id' => 500 + $cliente, 'invoice_number' => '0000' . $cliente,
            'total' => '50000', 'balance_due' => '50000', 'invoice_status' => 'pending',
            'due_date' => '2026-12-15', 'issue_date' => '2026-12-01', 'credit_balance' => '0',
            'total_due' => '50000', 'previous_due' => '0', 'pending_invoices' => 1, 'pending_detail' => [],
        ];
    }

    /** Recordatorio con la plantilla dada, el día 5 a las 09:00, para los clientes dados. */
    private function correrRecordatorio(string $cuerpo, array $filas): void
    {
        $tpl = Template::create([
            'tenant_id' => $this->tenant->id, 'name' => 'recordatorio_pago', 'language' => 'es_CO',
            'event_key' => 'payment_reminder', 'body' => $cuerpo, 'status' => 'approved', 'is_active' => true,
        ]);
        TenantNotificationRoute::create([
            'tenant_id' => $this->tenant->id, 'event_key' => BillingNotificationLog::KIND_REMINDER,
            'template_id' => $tpl->id, 'enabled' => true,
        ]);

        $repo = Mockery::mock(IspwatchRepository::class);
        $repo->shouldReceive('whatsappBillingConfigsForTenant')->andReturn([[
            'billing_id' => 1, 'router_names' => 'Core', 'create_day' => null, 'create_time' => null,
            'reminder_day' => 5, 'reminder_time' => '08:00', 'payment_reminder_enabled' => true,
            'cut_day' => null, 'cut_time' => null,
        ]]);
        $repo->shouldReceive('cycleCustomersForBilling')->andReturn($filas);
        $this->app->instance(IspwatchRepository::class, $repo);

        $whatsapp = Mockery::mock(WhatsAppService::class);
        $whatsapp->shouldReceive('forTenant')->andReturnSelf();
        $whatsapp->shouldReceive('sendTemplate')->andReturnUsing(function ($to, $name, $lang, $params) {
            $this->enviados[] = ['to' => $to, 'params' => $params];

            return ['success' => true, 'data' => ['messages' => [['id' => 'wamid.' . count($this->enviados)]]]];
        });
        $this->app->instance(WhatsAppService::class, $whatsapp);

        $this->artisan('whatsapp:billing-notify', ['--tenant' => $this->tenant->id, '--date' => '2026-12-05 09:00', '--force' => true])
            ->assertSuccessful();
    }

    public function test_el_recordatorio_sale_con_el_link_de_pago_del_cliente(): void
    {
        Http::fake([self::API . '/*' => Http::response($this->pagina([
            [10, 'https://isp.test/pagar/aaa'],
            [11, 'https://isp.test/pagar/bbb'],
        ]))]);

        $this->correrRecordatorio('Hola {{nombre_cliente}}, debes {{saldo}}. Paga aquí: {{link_pago}}', [
            $this->fila(10, '3001234567'),
            $this->fila(11, '3007654321'),
        ]);

        $this->assertCount(2, $this->enviados);
        $this->assertSame('https://isp.test/pagar/aaa', $this->enviados[0]['params']['link_pago']);
        $this->assertSame('https://isp.test/pagar/bbb', $this->enviados[1]['params']['link_pago']);
        // Dos clientes, una consulta: los links se piden por empresa, no por cliente.
        Http::assertSentCount(1);

        $this->assertStringContainsString('Paga aquí: https://isp.test/pagar/aaa', \DB::table('messages')->orderBy('id')->value('body'));
    }

    public function test_sin_link_el_aviso_no_sale_y_la_bitacora_dice_por_que(): void
    {
        // El cliente 11 no tiene link (p. ej. ispwatch sin Wompi activo lo
        // devuelve nulo): solo sale el del 10.
        Http::fake([self::API . '/*' => Http::response($this->pagina([
            [10, 'https://isp.test/pagar/aaa'],
            [11, null],
        ]))]);

        $this->correrRecordatorio('Hola {{nombre_cliente}}, paga aquí: {{link_pago}}', [
            $this->fila(10, '3001234567'),
            $this->fila(11, '3007654321'),
        ]);

        $this->assertCount(1, $this->enviados);

        $log = BillingNotificationLog::withoutGlobalScopes()->where('ispwatch_customer_id', 11)->first();
        $this->assertSame('skipped', $log->status);
        $this->assertStringContainsString('link de pago', $log->reason);
    }

    public function test_si_ispwatch_esta_caido_queda_fallido_para_que_el_catch_up_lo_reintente(): void
    {
        Http::fake([self::API . '/*' => Http::response([], 502)]);

        $this->correrRecordatorio('Paga aquí: {{link_pago}}', [$this->fila(10)]);

        $this->assertSame([], $this->enviados);
        $this->assertSame('failed', BillingNotificationLog::withoutGlobalScopes()->where('ispwatch_customer_id', 10)->value('status'));
    }

    public function test_una_plantilla_sin_link_pago_no_le_pregunta_nada_a_ispwatch(): void
    {
        Http::fake();

        $this->correrRecordatorio('Hola {{nombre_cliente}}, debes {{saldo}}.', [$this->fila(10)]);

        $this->assertCount(1, $this->enviados);
        $this->assertArrayNotHasKey('link_pago', $this->enviados[0]['params']);
        Http::assertNothingSent();
    }
}
