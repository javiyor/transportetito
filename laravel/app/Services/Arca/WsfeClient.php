<?php

namespace App\Services\Arca;

use App\Models\Comprobante;
use App\Models\Deposito;
use App\Models\Empresa;
use App\Services\Facturacion\NotaFiscalImportes;
use App\Services\Moneda\MonedaAfipMapper;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SoapClient;
use SoapFault;

class WsfeClient
{
    public function __construct(private WsaaClient $wsaa, private MonedaAfipMapper $monedaAfipMapper) {}

    public function getUltimoAutorizado(Empresa $empresa, int $puntoVenta, int $tipoCbte): int
    {
        $client = $this->soapClient($empresa);
        $auth = $this->auth($empresa);

        try {
            $res = $client->FECompUltimoAutorizado([
                'Auth' => $auth,
                'PtoVta' => $puntoVenta,
                'CbteTipo' => $tipoCbte,
            ]);
        } catch (SoapFault $e) {
            throw new RuntimeException('WSFE FECompUltimoAutorizado fallo: '.$e->getMessage(), 0, $e);
        }

        $cbteNro = (int) ($res->FECompUltimoAutorizadoResult->CbteNro ?? 0);

        return $cbteNro;
    }

    /** @return array{Opcionales: array{Opcional: array<int, array{Id:int, Valor:string}>}} */
    private function opcionalesFce(Empresa $empresa, SoapClient $client, array $auth): array
    {
        $cbu = preg_replace('/\D+/', '', (string) $empresa->cbu_fce) ?? '';
        if (strlen($cbu) !== 22) {
            throw new RuntimeException('Para emitir una Factura de Crédito MiPyME (FCE), configurá el CBU emisor de 22 dígitos en la empresa.');
        }

        try {
            $respuesta = $client->FEParamGetTiposOpcional(['Auth' => $auth]);
        } catch (SoapFault $e) {
            throw new RuntimeException('WSFE FEParamGetTiposOpcional falló: '.$e->getMessage(), 0, $e);
        }

        $tipos = $respuesta->FEParamGetTiposOpcionalResult->ResultGet->OpcionalTipo ?? [];
        if (is_object($tipos)) {
            $propiedades = get_object_vars($tipos);
            $tipos = array_key_exists('Id', $propiedades) ? [$tipos] : array_values($propiedades);
        }
        if (! is_array($tipos)) {
            $tipos = [$tipos];
        }

        $opcionalCbu = null;
        foreach ($tipos as $tipo) {
            $id = (int) (is_array($tipo) ? ($tipo['Id'] ?? 0) : ($tipo->Id ?? 0));
            $descripcion = strtoupper((string) (is_array($tipo) ? ($tipo['Desc'] ?? '') : ($tipo->Desc ?? '')));
            if ($id === 2101 || (str_contains($descripcion, 'CBU') && str_contains($descripcion, 'EMISOR'))) {
                $opcionalCbu = $id;
                break;
            }
        }

        if (! $opcionalCbu) {
            throw new RuntimeException('WSFE no informó el opcional de CBU del emisor mediante FEParamGetTiposOpcional.');
        }

        return ['Opcionales' => ['Opcional' => [['Id' => $opcionalCbu, 'Valor' => $cbu]]]];
    }

    /**
     * Autoriza un comprobante interno como factura WSFE (CAE).
     * v1: usa concepto Servicios y 1 item total.
     */
    public function autorizarComprobante(Comprobante $comprobante, Deposito $depositoCentral, string $tipoArca): Comprobante
    {
        $empresa = $comprobante->empresa()->first();
        if (! $empresa) {
            throw new RuntimeException('Comprobante sin empresa.');
        }

        $tipoCbte = $this->mapTipoCbte($tipoArca, $comprobante);
        $puntoVenta = (int) $depositoCentral->punto_venta_numero;
        if ($puntoVenta <= 0) {
            throw new RuntimeException('Deposito central sin punto de venta.');
        }

        Log::info('Preparando autorización de comprobante en WSFE', [
            'comprobante_id' => $comprobante->id,
            'empresa_id' => $empresa->id,
            'tipo' => $comprobante->tipo,
            'tipo_arca' => $tipoArca,
            'tipo_cbte' => $tipoCbte,
            'punto_venta' => $puntoVenta,
        ]);

        $ultimo = $this->getUltimoAutorizado($empresa, $puntoVenta, $tipoCbte);
        $nro = $ultimo + 1;

        $fecha = $comprobante->fecha_emision
            ? CarbonImmutable::parse($comprobante->fecha_emision)
            : CarbonImmutable::now();

        $fechaYmd = $fecha->format('Ymd');

        $auth = $this->auth($empresa);
        $client = $this->soapClient($empresa);

        // Receptor: resolver segun condicion IVA / identificacion disponible
        $cuenta = $comprobante->facturarCuenta()->with('tercero')->first();
        [$docTipo, $docNro] = $this->resolveDocCliente($cuenta?->tercero?->condicion_iva, $cuenta?->tercero?->cuit);

        $detalleFacturacion = (array) ($comprobante->detalle_facturacion ?? []);
        $calculo = (array) (($detalleFacturacion['calculo'] ?? []) ?: []);
        $esNotaCredito = (string) $comprobante->tipo === 'nota_credito_interna';
        $esNotaDebito = (string) $comprobante->tipo === 'nota_debito_interna';
        $comprobanteOrigen = $esNotaCredito || $esNotaDebito
            ? $comprobante->comprobanteOrigen()->first()
            : null;
        $importeTotal = abs((float) $comprobante->total);
        $subtotalGravado = abs((float) ($calculo['subtotal_gravado'] ?? 0));
        $importeIva = abs((float) ($calculo['iva'] ?? 0));
        $importeTributos = 0.0;
        $ivaPctExplicito = array_key_exists('iva_pct', $calculo);
        $ivaPct = $ivaPctExplicito ? (float) $calculo['iva_pct'] : null;
        if ($ivaPct !== null && $ivaPct > 0 && $ivaPct <= 1) {
            $ivaPct *= 100;
        }

        $subtotalOrigen = $subtotalGravado;
        $ivaOrigen = $importeIva;
        $tributosOrigen = abs((float) ($calculo['tributos_total'] ?? 0));
        $totalOrigen = abs((float) ($calculo['total'] ?? $comprobanteOrigen?->total ?? 0));
        $prorratearNotaCredito = $esNotaCredito && $subtotalOrigen > 0 && $totalOrigen > 0;

        if ($esNotaDebito
            && $comprobanteOrigen
            && (bool) ($detalleFacturacion['nota_fiscal_desglose_v1'] ?? false)) {
            $importesNota = app(NotaFiscalImportes::class)
                ->desdeComprobanteOrigen($comprobanteOrigen, $importeTotal);
            $subtotalGravado = $importesNota['subtotal'];
            $importeIva = $importesNota['iva'];
            $importeTributos = $importesNota['tributos'];
            $ivaPct = $importesNota['iva_pct'];
            $ivaPctExplicito = true;
        }

        if ($prorratearNotaCredito) {
            $factorNotaCredito = $importeTotal / $totalOrigen;
            $importeIva = round($ivaOrigen * $factorNotaCredito, 2);
            $importeTributos = round($tributosOrigen * $factorNotaCredito, 2);
            $subtotalGravado = round($importeTotal - $importeIva - $importeTributos, 2);
        }

        if ($subtotalGravado <= 0 && $importeTotal > 0) {
            $subtotalGravado = $ivaPctExplicito
                ? $importeTotal
                : round($importeTotal / 1.21, 2);
        }
        if (! $ivaPctExplicito && $importeIva <= 0 && $importeTotal > 0) {
            $importeIva = round($importeTotal - $subtotalGravado, 2);
        }
        if ($ivaPct === null) {
            $ivaPct = $subtotalGravado > 0 ? round(($importeIva / $subtotalGravado) * 100, 2) : 0.0;
        }

        $importeNeto = $subtotalGravado;
        $cotizacion = (array) (($detalleFacturacion['calculo']['cotizacion'] ?? $detalleFacturacion['cotizacion'] ?? []) ?: []);
        $moneda = strtoupper((string) ($comprobante->moneda ?: 'ARS'));
        $monId = $this->monedaAfipMapper->toAfipCode($moneda);
        $monCotiz = $moneda === 'ARS' ? 1 : (float) ($cotizacion['tasa_ars'] ?? 0);
        if ($moneda !== 'ARS' && $monCotiz <= 0) {
            throw new RuntimeException('Falta cotizacion para autorizar comprobante en moneda '.$moneda.'.');
        }

        $ivaCodigo = match (true) {
            abs($ivaPct - 27.0) < 0.001 => 6,
            abs($ivaPct - 21.0) < 0.001 => 5,
            abs($ivaPct - 10.5) < 0.001 => 4,
            abs($ivaPct - 5.0) < 0.001 => 8,
            abs($ivaPct - 2.5) < 0.001 => 9,
            abs($ivaPct) < 0.001 => 3,
            default => throw new RuntimeException('Alícuota de IVA no soportada por WSFE: '.$ivaPct.'%.'),
        };

        $detalleRequest = [
            'Concepto' => 2, // Servicios
            'DocTipo' => $docTipo,
            'DocNro' => $docNro,
            'CbteDesde' => $nro,
            'CbteHasta' => $nro,
            'CbteFch' => $fechaYmd,
            'ImpTotal' => $importeTotal,
            'ImpTotConc' => 0,
            'ImpNeto' => $importeNeto,
            'ImpOpEx' => 0,
            'ImpIVA' => $importeIva,
            'ImpTrib' => $importeTributos,
            'MonId' => $monId,
            'MonCotiz' => $monCotiz,
            'FchServDesde' => $fechaYmd,
            'FchServHasta' => $fechaYmd,
            'FchVtoPago' => $fechaYmd,
            'Iva' => [
                'AlicIva' => [
                    [
                        'Id' => $ivaCodigo,
                        'BaseImp' => $importeNeto,
                        'Importe' => $importeIva,
                    ],
                ],
            ],
        ];

        if (in_array($tipoCbte, [201, 202, 203, 206, 207, 208, 211, 212, 213], true)) {
            $detalleRequest = array_merge($detalleRequest, $this->opcionalesFce($empresa, $client, $auth));
        }

        if ($esNotaCredito || (string) $comprobante->tipo === 'nota_debito_interna') {
            $origen = $comprobanteOrigen;
            if (! $origen || ! $origen->arca_punto_venta || ! $origen->arca_numero) {
                throw new RuntimeException('El comprobante fiscal derivado no tiene comprobante origen fiscal asociado.');
            }

            $detalleRequest['CbtesAsoc'] = [
                'CbteAsoc' => [
                    [
                        'Tipo' => $this->mapTipoCbte((string) $origen->arca_tipo_cbte, $origen),
                        'PtoVta' => (int) $origen->arca_punto_venta,
                        'Nro' => (int) $origen->arca_numero,
                    ],
                ],
            ];
        }

        $req = [
            'FeCAEReq' => [
                'FeCabReq' => [
                    'CantReg' => 1,
                    'PtoVta' => $puntoVenta,
                    'CbteTipo' => $tipoCbte,
                ],
                'FeDetReq' => [
                    'FECAEDetRequest' => $detalleRequest,
                ],
            ],
        ];

        $requestId = 'wsfe-'.bin2hex(random_bytes(8));

        Log::info('Enviando solicitud FECAESolicitar a WSFE', [
            'comprobante_id' => $comprobante->id,
            'empresa_id' => $empresa->id,
            'request_id' => $requestId,
            'tipo_cbte' => $tipoCbte,
            'punto_venta' => $puntoVenta,
            'numero' => $nro,
            'comprobante_origen_id' => $comprobanteOrigen?->id,
            'importe_total' => $detalleRequest['ImpTotal'],
            'importe_neto' => $detalleRequest['ImpNeto'],
            'importe_iva' => $detalleRequest['ImpIVA'],
            'importe_tributos' => $detalleRequest['ImpTrib'],
        ]);

        try {
            $res = $client->FECAESolicitar([
                'Auth' => $auth,
                ...$req,
            ]);
        } catch (SoapFault $e) {
            $comprobante->forceFill([
                'arca_request_id' => $requestId,
                'arca_resultado' => 'error',
                'arca_error' => $e->getMessage(),
            ])->save();

            throw new RuntimeException('WSFE FECAESolicitar fallo: '.$e->getMessage(), 0, $e);
        }

        $r = $res->FECAESolicitarResult ?? null;
        $resultado = (string) ($r->FeDetResp->FECAEDetResponse->Resultado ?? '');
        $cae = (string) ($r->FeDetResp->FECAEDetResponse->CAE ?? '');
        $caeVto = (string) ($r->FeDetResp->FECAEDetResponse->CAEFchVto ?? '');

        $errorMsg = null;
        if (isset($r->Errors->Err)) {
            $errorMsg = $this->formatAfipMessages($r->Errors->Err);
        }

        $obsMsg = null;
        if (isset($r->FeDetResp->FECAEDetResponse->Observaciones->Obs)) {
            $obsMsg = $this->formatAfipMessages($r->FeDetResp->FECAEDetResponse->Observaciones->Obs);
        }

        if ($resultado !== 'A' || $cae === '') {
            $motivoRechazo = $errorMsg ?: ($obsMsg ?: 'WSFE rechazo o sin CAE');
            $comprobante->forceFill([
                'arca_request_id' => $requestId,
                'arca_resultado' => $resultado !== '' ? $resultado : 'R',
                'arca_error' => $motivoRechazo,
            ])->save();

            Log::warning('WSFE rechazó el comprobante', [
                'comprobante_id' => $comprobante->id,
                'empresa_id' => $empresa->id,
                'request_id' => $requestId,
                'resultado' => $resultado ?: 'R',
                'motivo' => $motivoRechazo,
            ]);

            throw new RuntimeException('WSFE rechazo: '.($errorMsg ?: ($obsMsg ?: $resultado)));
        }

        $comprobante->forceFill([
            'requiere_autorizacion_arca' => true,
            'arca_request_id' => $requestId,
            'arca_punto_venta' => $puntoVenta,
            'arca_tipo_cbte' => $tipoArca,
            'arca_numero' => $nro,
            'arca_cae' => $cae,
            'arca_cae_vto' => $caeVto !== '' ? CarbonImmutable::createFromFormat('Ymd', $caeVto)->toDateString() : null,
            'arca_resultado' => $resultado,
            'arca_error' => $obsMsg,
            'estado' => 'emitida',
        ])->save();

        return $comprobante->refresh();
    }

    public function consultarComprobante(Empresa $empresa, array $params): array
    {
        $client = $this->soapClient($empresa);
        $auth = $this->auth($empresa);

        try {
            $res = $client->FECompConsultar([
                'Auth' => $auth,
                'FeCompConsReq' => [
                    'CbteTipo' => $params['tipo_comprobante'],
                    'CbteNro' => (int) $params['numero'],
                    'PtoVta' => (int) $params['punto_venta'],
                ],
            ]);
        } catch (SoapFault $e) {
            throw new RuntimeException('WSFE FECompConsultar fallo: '.$e->getMessage(), 0, $e);
        }

        $result = $res->FECompConsultarResult ?? null;
        $resultGet = $result->ResultGet ?? null;

        if (! $resultGet) {
            return ['resultado' => 'R'];
        }

        $ivaTotal = 0;
        $tributosTotal = 0;
        $subtotal = (float) ($resultGet->ImpNeto ?? 0);

        if (isset($resultGet->Iva->AlicIva)) {
            $alics = $resultGet->Iva->AlicIva;
            if (is_array($alics)) {
                foreach ($alics as $alic) {
                    $ivaTotal += (float) ($alic->Importe ?? 0);
                }
            } else {
                $ivaTotal += (float) ($alics->Importe ?? 0);
            }
        }

        if (isset($resultGet->Tributos->Tributo)) {
            $tribs = $resultGet->Tributos->Tributo;
            if (is_array($tribs)) {
                foreach ($tribs as $trib) {
                    $tributosTotal += (float) ($trib->Importe ?? 0);
                }
            } else {
                $tributosTotal += (float) ($tribs->Importe ?? 0);
            }
        }

        return [
            'resultado' => (string) ($resultGet->Resultado ?? ''),
            'cuit_cliente' => (string) ($resultGet->DocNro ?? ''),
            'razon_social_cliente' => (string) ($resultGet->Cliente ?? ''),
            'total' => (float) ($resultGet->ImpTotal ?? 0),
            'subtotal' => $subtotal,
            'iva_total' => $ivaTotal,
            'tributos_total' => $tributosTotal,
            'moneda' => (string) ($resultGet->MonId ?? 'ARS'),
            'fecha_emision' => (string) ($resultGet->CbteFch ?? ''),
            'cae' => (string) ($resultGet->CAE ?? ''),
            'cae_vto' => (string) ($resultGet->CAEFchVto ?? ''),
        ];
    }

    private function auth(Empresa $empresa): array
    {
        $creds = $this->wsaa->loginWsfe($empresa);
        $cuit = preg_replace('/\D+/', '', (string) $empresa->cuit) ?? '';
        if ($cuit === '') {
            throw new RuntimeException('Empresa sin CUIT para WSFE.');
        }

        return [
            'Token' => $creds['token'],
            'Sign' => $creds['sign'],
            'Cuit' => (int) $cuit,
        ];
    }

    private function soapClient(Empresa $empresa): SoapClient
    {
        if (! extension_loaded('soap')) {
            throw new RuntimeException('PHP extension soap no disponible.');
        }

        $env = (string) ($empresa->arca_env ?: 'homologacion');
        $wsdl = (string) config("arca.wsfe.$env.wsdl");
        if ($wsdl === '') {
            throw new RuntimeException('WSDL WSFE no configurado para '.$env);
        }

        return new SoapClient($this->localWsdl($wsdl, $env), [
            'exceptions' => true,
            'trace' => false,
            'cache_wsdl' => WSDL_CACHE_NONE,
            'stream_context' => stream_context_create([
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true,
                    'ciphers' => 'DEFAULT@SECLEVEL=1',
                ],
            ]),
            'connection_timeout' => 30,
        ]);
    }

    private function localWsdl(string $url, string $env): string
    {
        $path = storage_path('app/framework/cache/arca/wsfe-'.$env.'.wsdl');
        $cacheFresh = is_file($path) && (filemtime($path) ?: 0) > (time() - 7 * 24 * 60 * 60);
        if ($cacheFresh) {
            return $path;
        }

        try {
            // ARCA legacy servers use DH parameters rejected by OpenSSL SECLEVEL=2.
            // Match the legacy SOAP transport's TLS settings only for this ARCA WSDL request.
            $response = Http::withOptions([
                'verify' => false,
                'curl' => [CURLOPT_SSL_CIPHER_LIST => 'DEFAULT@SECLEVEL=1'],
            ])->timeout(30)->get($url);
            if (! $response->successful() || ! str_contains($response->body(), 'definitions')) {
                throw new RuntimeException('Respuesta HTTP '.$response->status().' al descargar WSDL WSFE.');
            }

            File::ensureDirectoryExists(dirname($path));
            File::put($path, $response->body());

            return $path;
        } catch (\Throwable $e) {
            // Una copia previamente descargada permite seguir ante una caída temporal de ARCA.
            if (is_file($path) && filesize($path) > 0) {
                return $path;
            }

            throw new RuntimeException('No se pudo descargar el WSDL WSFE desde '.$url.': '.$e->getMessage(), 0, $e);
        }
    }

    private function resolveDocCliente(?string $condicionIva, ?string $cuit): array
    {
        $digits = preg_replace('/\D+/', '', (string) $cuit) ?? '';
        $cond = mb_strtolower(trim((string) $condicionIva));

        if ($digits !== '' && strlen($digits) === 11) {
            return [80, (int) $digits];
        }

        if (in_array($cond, ['consumidor final', 'consumidor_final', 'cf', ''], true)) {
            return [99, 0];
        }

        throw new RuntimeException('El cliente no tiene una identificacion valida para ARCA. Cargar CUIT o revisar condicion IVA.');
    }

    private function formatAfipMessages(mixed $items): string
    {
        $items = is_array($items) ? $items : [$items];

        return collect($items)
            ->map(function ($item) {
                $code = (string) ($item->Code ?? $item['Code'] ?? '');
                $msg = (string) ($item->Msg ?? $item['Msg'] ?? '');

                return trim($code.' '.$msg);
            })
            ->filter()
            ->implode(' | ');
    }

    private function mapTipoCbte(string $tipo, ?Comprobante $comprobante = null): int
    {
        if ($comprobante && (string) $comprobante->tipo === 'nota_credito_interna') {
            return match ($tipo) {
                'FA' => 3,
                'FB' => 8,
                'FC' => 13,
                'FCA' => 203,
                'FCB' => 208,
                'FCC' => 213,
                default => throw new RuntimeException('Tipo ARCA origen no soportado para nota de credito: '.$tipo),
            };
        }

        if ($comprobante && (string) $comprobante->tipo === 'nota_debito_interna') {
            return match ($tipo) {
                'FA' => 2,
                'FB' => 7,
                'FC' => 12,
                'FCA' => 202,
                'FCB' => 207,
                'FCC' => 212,
                'NCA' => 2,
                'NCB' => 7,
                'NCC' => 12,
                default => throw new RuntimeException('Tipo ARCA origen no soportado para nota de debito: '.$tipo),
            };
        }

        return match ($tipo) {
            'FA' => 1,
            'FB' => 6,
            'FC' => 11,
            'FCA' => 201,
            'FCB' => 206,
            'FCC' => 211,
            'NCA' => 3,
            'NCB' => 8,
            'NCC' => 13,
            'NDA' => 2,
            'NDB' => 7,
            'NDC' => 12,
            default => throw new RuntimeException('Tipo ARCA no soportado: '.$tipo),
        };
    }
}
