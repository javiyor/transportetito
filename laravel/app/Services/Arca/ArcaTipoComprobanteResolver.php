<?php

namespace App\Services\Arca;

class ArcaTipoComprobanteResolver
{
    /**
     * @return array<int, array{code:string,label:string}>
     */
    public function opcionesFactura(?string $emisorCondicionIva, ?string $clienteCondicionIva, ?float $importeTotal = null, ?string $clienteCuit = null): array
    {
        $emisor = $this->normalizarCondicionIva($emisorCondicionIva);
        $cliente = $this->normalizarCondicionIva($clienteCondicionIva);
        $permiteCredito = $this->permiteFacturaCredito($emisor, $cliente, $importeTotal, $clienteCuit);

        if ($emisor === 'ri') {
            if ($cliente === 'ri') {
                $out = [
                    ['code' => 'FA', 'label' => 'Factura A (código ARCA 01)'],
                ];
                if ($permiteCredito) {
                    $out[] = ['code' => 'FCA', 'label' => 'Factura de Crédito A (código ARCA 201)'];
                }

                return $out;
            }

            $out = [
                ['code' => 'FB', 'label' => 'Factura B (código ARCA 06)'],
            ];
            if ($permiteCredito) {
                $out[] = ['code' => 'FCB', 'label' => 'Factura de Crédito B (código ARCA 206)'];
            }

            return $out;
        }

        $out = [
            ['code' => 'FC', 'label' => 'Factura C (código ARCA 11)'],
        ];
        if ($permiteCredito) {
            $out[] = ['code' => 'FCC', 'label' => 'Factura de Crédito C (código ARCA 211)'];
        }

        return $out;
    }

    /**
     * @return array<int, array{code:string,label:string}>
     */
    public function opcionesFacturaYNotaDebito(?string $emisorCondicionIva, ?string $clienteCondicionIva, ?float $importeTotal = null, ?string $clienteCuit = null): array
    {
        $facturas = $this->opcionesFactura($emisorCondicionIva, $clienteCondicionIva, $importeTotal, $clienteCuit);
        $notasDebito = [];

        foreach ($facturas as $factura) {
            $nota = match ($factura['code']) {
                'FA' => ['code' => 'NDA', 'label' => 'Nota de Débito A (código ARCA 02)'],
                'FB' => ['code' => 'NDB', 'label' => 'Nota de Débito B (código ARCA 07)'],
                'FC' => ['code' => 'NDC', 'label' => 'Nota de Débito C (código ARCA 12)'],
                'FCA' => ['code' => 'NDFCA', 'label' => 'Nota de Débito FCE A (código ARCA 202)'],
                'FCB' => ['code' => 'NDFCB', 'label' => 'Nota de Débito FCE B (código ARCA 207)'],
                'FCC' => ['code' => 'NDFCC', 'label' => 'Nota de Débito FCE C (código ARCA 212)'],
                default => null,
            };

            if ($nota) {
                $notasDebito[] = $nota;
            }
        }

        return [...$facturas, ...$notasDebito];
    }

    public function resolverLetra(?string $emisorCondicionIva, ?string $clienteCondicionIva): string
    {
        $emisor = $this->normalizarCondicionIva($emisorCondicionIva);
        $cliente = $this->normalizarCondicionIva($clienteCondicionIva);

        if ($emisor === 'ri') {
            return $cliente === 'ri' ? 'A' : 'B';
        }

        return 'C';
    }

    public function corregirTipo(?string $emisorCondicionIva, ?string $clienteCondicionIva, string $tipoActual): string
    {
        $letra = $this->resolverLetra($emisorCondicionIva, $clienteCondicionIva);

        $base = match (true) {
            in_array($tipoActual, ['FA', 'FB', 'FC', 'F']) => 'F',
            in_array($tipoActual, ['NDA', 'NDB', 'NDC']) => 'ND',
            in_array($tipoActual, ['NCA', 'NCB', 'NCC']) => 'NC',
            in_array($tipoActual, ['FCA', 'FCB', 'FCC']) => 'FC',
            default => null,
        };

        return $base ? $base.$letra : $tipoActual;
    }

    public function permiteFacturaCredito(?string $emisorCondicionIva, ?string $clienteCondicionIva, ?float $importeTotal = null, ?string $clienteCuit = null): bool
    {
        $emisor = $this->normalizarCondicionIva($emisorCondicionIva);
        $cliente = $this->normalizarCondicionIva($clienteCondicionIva);
        $cuit = preg_replace('/\D+/', '', (string) $clienteCuit) ?? '';

        return $emisor === 'ri'
            && $cliente === 'ri'
            && $cuit !== ''
            && strlen($cuit) === 11
            && ((float) ($importeTotal ?? 0)) >= 0;
    }

    public function normalizarCondicionIva(?string $value): string
    {
        $v = mb_strtolower(trim((string) $value));
        $v = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $v);
        $v = preg_replace('/^iva\s+/', '', $v) ?? $v;

        return match (true) {
            in_array($v, ['ri', 'responsable inscripto', 'responsable_inscripto'], true) => 'ri',
            in_array($v, ['monotributo', 'monotributista', 'mt'], true) => 'monotributo',
            in_array($v, ['exento', 'sujeto exento', 'iva exento', 'iva_exento'], true) => 'exento',
            in_array($v, ['consumidor final', 'consumidor_final', 'cf'], true) => 'consumidor_final',
            default => $v,
        };
    }

    public static function normalizeTipoCbte(string $tipo): string
    {
        $map = [
            '01' => 'FA', '02' => 'NDA', '03' => 'NCA',
            '06' => 'FB', '07' => 'NDB', '08' => 'NCB',
            '11' => 'FC', '12' => 'NDC', '13' => 'NCC',
            '15' => 'FE', '16' => 'NDE', '17' => 'NCE',
            '51' => 'FM', '52' => 'NDM', '53' => 'NCM',
        ];

        return $map[$tipo] ?? $tipo;
    }
}
