<?php

namespace App\Http\Controllers\Facturacion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ManifiestoIngreso;
use App\Models\Pedido;
use App\Models\TerceroCuenta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManifiestoFacturaPreparacionUpdateController extends Controller
{
    public function __invoke(Request $request, ManifiestoIngreso $manifiesto): RedirectResponse
    {
        $user = $request->user();
        $puedeOperarEmpresa = (int) $user->current_empresa_id === (int) $manifiesto->empresa_id
            || $user->hasRole('admin')
            || $user->empresas()->where('empresas.id', $manifiesto->empresa_id)->exists();
        abort_unless($puedeOperarEmpresa, 404);

        $data = $request->validate([
            'remitente_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'destinatario_cuenta_id' => ['required', 'integer', 'exists:tercero_cuentas,id'],
            'facturar_en_destino' => ['required', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.pedido_id' => ['required', 'integer', 'distinct'],
            'items.*.remito_numero' => ['nullable', 'string', 'max:255'],
            'items.*.bultos' => ['required', 'integer', 'min:0'],
            'items.*.palets' => ['required', 'integer', 'min:0'],
            'items.*.valor_declarado' => ['required', 'numeric', 'min:0'],
            'items.*.cr_importe' => ['nullable', 'numeric', 'min:0'],
            'items.*.es_devolucion' => ['nullable', 'boolean'],
            'items.*.observacion' => ['nullable', 'string', 'max:1000'],
        ]);

        $cuentas = TerceroCuenta::query()
            ->where('empresa_id', $manifiesto->empresa_id)
            ->whereIn('id', [$data['remitente_cuenta_id'], $data['destinatario_cuenta_id']])
            ->get(['id', 'empresa_id', 'tercero_id'])
            ->keyBy('id');

        if (! $cuentas->has($data['remitente_cuenta_id']) || ! $cuentas->has($data['destinatario_cuenta_id'])) {
            throw ValidationException::withMessages([
                'remitente_cuenta_id' => 'Seleccioná remitente y destinatario de la empresa del manifiesto.',
            ]);
        }

        $pedidoIds = collect($data['items'])->pluck('pedido_id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($request, $manifiesto, $data, $pedidoIds, $cuentas) {
            $pedidos = Pedido::query()
                ->where('manifiesto_ingreso_id', $manifiesto->id)
                ->whereIn('id', $pedidoIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($pedidos->count() !== count($pedidoIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Uno o más pedidos ya no pertenecen a este manifiesto.',
                ]);
            }

            foreach ($data['items'] as $item) {
                $pedido = $pedidos->get((int) $item['pedido_id']);
                if (! $pedido || $pedido->comprobantes()->exists()) {
                    throw ValidationException::withMessages([
                        'items' => 'Solo se pueden editar pedidos pendientes de facturar.',
                    ]);
                }

                $anterior = [
                    'remitente_cuenta_id' => $pedido->remitente_cuenta_id,
                    'destinatario_cuenta_id' => $pedido->destinatario_cuenta_id,
                    'remito_numero' => $pedido->remito_numero,
                    'bultos' => $pedido->bultos,
                    'palets' => $pedido->palets,
                    'valor_declarado' => $pedido->valor_declarado,
                    'cr_importe' => $pedido->cr_importe,
                    'paga' => $pedido->paga,
                    'observacion' => $pedido->observacion,
                ];

                $pedido->update([
                    'remitente_cuenta_id' => $cuentas[$data['remitente_cuenta_id']]->id,
                    'remitente_tercero_id' => $cuentas[$data['remitente_cuenta_id']]->tercero_id,
                    'destinatario_cuenta_id' => $cuentas[$data['destinatario_cuenta_id']]->id,
                    'destinatario_tercero_id' => $cuentas[$data['destinatario_cuenta_id']]->tercero_id,
                    'remito_numero' => $item['remito_numero'] ?? null,
                    'bultos' => $item['bultos'],
                    'palets' => $item['palets'],
                    'valor_declarado' => $item['valor_declarado'],
                    'cr_importe' => $item['cr_importe'] ?? null,
                    'paga' => $data['facturar_en_destino'] ? 'destino' : 'origen',
                    'es_devolucion' => (bool) ($item['es_devolucion'] ?? false),
                    'observacion' => $item['observacion'] ?? null,
                    'recepcion_corregido_por_user_id' => $request->user()->id,
                    'recepcion_corregido_at' => now(),
                ]);

                AuditLog::query()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'pedido.factura_manifiesto_actualizada',
                    'subject_type' => Pedido::class,
                    'subject_id' => $pedido->id,
                    'context' => [
                        'manifiesto_id' => $manifiesto->id,
                        'anterior' => $anterior,
                        'nuevo' => $item + [
                            'remitente_cuenta_id' => $cuentas[$data['remitente_cuenta_id']]->id,
                            'destinatario_cuenta_id' => $cuentas[$data['destinatario_cuenta_id']]->id,
                            'paga' => $data['facturar_en_destino'] ? 'destino' : 'origen',
                        ],
                    ],
                ]);
            }
        });

        return back()->with('success', 'Datos de la factura y sus pedidos actualizados.');
    }
}
