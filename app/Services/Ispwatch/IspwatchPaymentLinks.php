<?php

namespace App\Services\Ispwatch;

use App\Models\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Links de pago en línea (Wompi) de los clientes de un ISP, para `{{link_pago}}`
 * en los avisos de facturación (KAN-155).
 *
 * POR QUÉ LA API Y NO LA BASE: el link es `/pagar/{token}` y el token lo crea
 * ispwatch la primera vez que alguien lo pide. La conexión de Converza a la base
 * de ispwatch es de solo lectura, así que leyendo `customer_payment_links` solo
 * veríamos los tokens que ya existen y el cliente que nunca abrió uno se quedaría
 * sin link. La API de socios (`GET /api/v1/partner/invoices`) los crea en bloque
 * y devuelve la URL ya armada en `payment_url`; armarla aquí obligaría a saber
 * en qué dominio vive la página de pago.
 *
 * El link es POR CLIENTE, no por factura, y no lleva monto: cobra lo que el
 * cliente deba al abrirlo. ispwatch lo devuelve nulo si el ISP no tiene Wompi
 * activo o si la factura no debe nada.
 *
 * Credencial: la misma `tenants.ispwatch_api_token` de la empresa. Para esto
 * necesita el permiso `read:billing` y que la IP del servidor esté en su lista
 * de IPs permitidas (la API de socios la exige).
 *
 * Costo: la tarea de avisos corre cada minuto y el lote se drena paceado durante
 * varios minutos. Una respuesta buena se guarda {@see CACHE_MINUTES} minutos por
 * empresa y ciclo; un error no se guarda, para reintentar al minuto siguiente.
 */
final class IspwatchPaymentLinks
{
    public const PATH = '/api/v1/partner/invoices';

    private const PER_PAGE = 100;

    /** Tope de páginas por consulta: 100 × 100 facturas en el ciclo es un ISP de 10.000 clientes. */
    private const MAX_PAGES = 100;

    public const CACHE_MINUTES = 10;

    /**
     * Links de los clientes que tienen factura emitida entre `$from` y `$to`.
     *
     * @return array{urls: array<int, string>, error: ?string, transient: bool}
     *   `urls`: id de cliente en ispwatch ⇒ URL. `error`: por qué no se pudo
     *   consultar (null si se pudo, aunque no haya ningún link). `transient`:
     *   el error es de conexión y se arregla solo (reintentar), no de
     *   configuración.
     */
    public function forCycle(Tenant $tenant, string $from, string $to): array
    {
        if (! $this->configured($tenant)) {
            return $this->failure('La empresa no tiene credencial de la API de ispwatch: sin ella no hay link de pago.', false);
        }

        $key = "ispwatch:payment-links:{$tenant->id}:{$from}:{$to}";

        if (is_array($cached = Cache::get($key))) {
            return ['urls' => $cached, 'error' => null, 'transient' => false];
        }

        $result = $this->fetch($tenant, $from, $to);

        if ($result['error'] === null) {
            Cache::put($key, $result['urls'], now()->addMinutes(self::CACHE_MINUTES));
        }

        return $result;
    }

    private function configured(Tenant $tenant): bool
    {
        return filled(config('services.ispwatch_api.url'))
            && filled($tenant->getRawOriginal('ispwatch_api_token'));
    }

    /** @return array{urls: array<int, string>, error: ?string, transient: bool} */
    private function fetch(Tenant $tenant, string $from, string $to): array
    {
        $urls = [];
        $url  = rtrim((string) config('services.ispwatch_api.url'), '/') . self::PATH;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            try {
                $response = Http::withToken((string) $tenant->ispwatch_api_token)
                    ->acceptJson()
                    ->connectTimeout(10)
                    ->timeout(max(10, (int) config('services.ispwatch_api.timeout', 60)))
                    ->get($url, [
                        'from'     => $from,
                        'to'       => $to,
                        'per_page' => self::PER_PAGE,
                        'page'     => $page,
                    ]);
            } catch (ConnectionException $e) {
                return $this->failure('Sin conexión con ispwatch para traer los links de pago: ' . mb_substr($e->getMessage(), 0, 200), true);
            }

            $status = $response->status();

            if ($status === 429 || $status >= 500) {
                return $this->failure("ispwatch respondió {$status} al pedir los links de pago.", true);
            }

            if ($status !== 200) {
                return $this->failure(match ($status) {
                    401     => 'ispwatch no reconoció la credencial de la empresa al pedir los links de pago (¿la revocaron o venció?).',
                    403     => 'La credencial de la empresa no puede leer facturas en ispwatch: necesita el permiso read:billing y la IP del servidor en su lista.',
                    default => "ispwatch respondió {$status} al pedir los links de pago.",
                }, false);
            }

            foreach ((array) $response->json('data', []) as $invoice) {
                $customerId = $invoice['customer_id'] ?? null;
                $link       = $invoice['payment_url'] ?? null;

                // El mismo link sirve para todas las facturas del cliente: basta
                // con el primero que llegue.
                if (is_numeric($customerId) && is_string($link) && $link !== '') {
                    $urls[(int) $customerId] ??= $link;
                }
            }

            if ($page >= (int) $response->json('meta.last_page', 1)) {
                break;
            }
        }

        return ['urls' => $urls, 'error' => null, 'transient' => false];
    }

    /** @return array{urls: array<int, string>, error: string, transient: bool} */
    private function failure(string $error, bool $transient): array
    {
        return ['urls' => [], 'error' => $error, 'transient' => $transient];
    }
}
