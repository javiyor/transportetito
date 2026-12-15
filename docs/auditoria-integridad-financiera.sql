-- Solo lectura. Ejecutar en una sesión PostgreSQL dedicada a la auditoría.
-- Puede agregarse un filtro `AND empresa_id = <id>` en cada consulta para acotar.
BEGIN TRANSACTION READ ONLY;

-- 1. Asientos confirmados desbalanceados.
SELECT
    a.empresa_id,
    a.id AS asiento_id,
    a.fecha,
    a.referencia_tipo,
    a.referencia_id,
    COUNT(l.id) AS lineas,
    ROUND(COALESCE(SUM(l.debe), 0), 2) AS debe,
    ROUND(COALESCE(SUM(l.haber), 0), 2) AS haber,
    ROUND(COALESCE(SUM(l.debe - l.haber), 0), 2) AS diferencia
FROM asientos_contables a
LEFT JOIN asiento_lineas l ON l.asiento_id = a.id
WHERE a.estado = 'confirmado'
GROUP BY a.empresa_id, a.id, a.fecha, a.referencia_tipo, a.referencia_id
HAVING ABS(ROUND(COALESCE(SUM(l.debe - l.haber), 0), 2)) > 0.01
ORDER BY a.empresa_id, a.fecha, a.id;

-- 2. Referencias con más de un asiento confirmado.
SELECT empresa_id, referencia_tipo, referencia_id, COUNT(*) AS asientos,
       ARRAY_AGG(id ORDER BY id) AS asiento_ids
FROM asientos_contables
WHERE estado = 'confirmado'
  AND referencia_tipo IS NOT NULL
  AND referencia_id IS NOT NULL
GROUP BY empresa_id, referencia_tipo, referencia_id
HAVING COUNT(*) > 1
ORDER BY empresa_id, referencia_tipo, referencia_id;

-- 3. Recibos confirmados sin asiento de cobro.
SELECT r.empresa_id, r.id AS recibo_id, r.numero_interno, r.fecha, r.tercero_cuenta_id, r.total, r.moneda
FROM recibos r
WHERE r.estado = 'confirmado'
  AND NOT EXISTS (
      SELECT 1 FROM asientos_contables a
      WHERE a.empresa_id = r.empresa_id
        AND a.referencia_tipo = 'recibo'
        AND a.referencia_id = r.id
        AND a.estado = 'confirmado'
  )
ORDER BY r.empresa_id, r.fecha, r.id;

-- 4. Cuenta corriente de recibos anulados: el neto de sus movimientos debe ser cero.
SELECT r.empresa_id, r.id AS recibo_id, r.numero_interno,
       ROUND(COALESCE(SUM(m.importe_signed), 0), 2) AS neto_ctacte,
       COUNT(m.id) AS movimientos
FROM recibos r
LEFT JOIN cta_cte_movimientos m
  ON m.empresa_id = r.empresa_id
 AND m.referencia_tipo = 'recibo'
 AND m.referencia_id = r.id
WHERE r.estado = 'anulada'
GROUP BY r.empresa_id, r.id, r.numero_interno
HAVING ABS(ROUND(COALESCE(SUM(m.importe_signed), 0), 2)) > 0.01
ORDER BY r.empresa_id, r.id;

-- 5. Recibos anulados cuyo asiento original no tiene contraasiento registrado.
SELECT r.empresa_id, r.id AS recibo_id, r.numero_interno,
       ARRAY_AGG(a.id ORDER BY a.id) FILTER (WHERE a.referencia_tipo = 'recibo') AS asientos_originales
FROM recibos r
JOIN asientos_contables a
  ON a.empresa_id = r.empresa_id
 AND a.referencia_id = r.id
 AND a.referencia_tipo = 'recibo'
WHERE r.estado = 'anulada'
  AND NOT EXISTS (
      SELECT 1 FROM asientos_contables contra
      WHERE contra.empresa_id = r.empresa_id
        AND contra.referencia_tipo = 'anulacion_recibo'
        AND contra.referencia_id = r.id
  )
GROUP BY r.empresa_id, r.id, r.numero_interno
ORDER BY r.empresa_id, r.id;

-- 6. Movimientos de cuenta corriente con empresa distinta a la de su cuenta.
SELECT m.id AS movimiento_id, m.empresa_id AS empresa_movimiento,
       tc.empresa_id AS empresa_cuenta, m.tercero_cuenta_id, m.fecha,
       m.tipo, m.importe_signed, m.referencia_tipo, m.referencia_id
FROM cta_cte_movimientos m
JOIN tercero_cuentas tc ON tc.id = m.tercero_cuenta_id
WHERE m.empresa_id <> tc.empresa_id
ORDER BY m.empresa_id, m.id;

-- 7. Líneas contables que apuntan a una cuenta de otra empresa.
SELECT a.empresa_id AS empresa_asiento, a.id AS asiento_id,
       l.id AS linea_id, l.cuenta_contable_id, c.empresa_id AS empresa_cuenta,
       a.fecha, a.referencia_tipo, a.referencia_id
FROM asientos_contables a
JOIN asiento_lineas l ON l.asiento_id = a.id
JOIN cuentas_contables c ON c.id = l.cuenta_contable_id
WHERE a.empresa_id <> c.empresa_id
ORDER BY a.empresa_id, a.fecha, a.id, l.id;

-- 8. CUIT duplicados por empresa (normaliza puntos, guiones y espacios).
SELECT tc.empresa_id,
       REGEXP_REPLACE(COALESCE(t.cuit, ''), '[^0-9]', '', 'g') AS cuit_normalizado,
       COUNT(*) AS cuentas,
       ARRAY_AGG(tc.id ORDER BY tc.id) AS tercero_cuenta_ids,
       ARRAY_AGG(COALESCE(t.razon_social, tc.nombre_cuenta, '') ORDER BY tc.id) AS nombres,
       ARRAY_AGG(tc.activo ORDER BY tc.id) AS activas
FROM tercero_cuentas tc
JOIN terceros t ON t.id = tc.tercero_id
WHERE COALESCE(t.cuit, '') <> ''
GROUP BY tc.empresa_id, REGEXP_REPLACE(COALESCE(t.cuit, ''), '[^0-9]', '', 'g')
HAVING COUNT(*) > 1
ORDER BY tc.empresa_id, cuit_normalizado;

-- 9. Comprobantes fiscales posiblemente duplicados por punto de venta, tipo y número.
SELECT empresa_id, arca_punto_venta, arca_tipo_cbte, arca_numero,
       COUNT(*) AS comprobantes, ARRAY_AGG(id ORDER BY id) AS comprobante_ids
FROM comprobantes
WHERE COALESCE(arca_cae, '') <> ''
  AND arca_punto_venta IS NOT NULL
  AND arca_tipo_cbte IS NOT NULL
  AND arca_numero IS NOT NULL
GROUP BY empresa_id, arca_punto_venta, arca_tipo_cbte, arca_numero
HAVING COUNT(*) > 1
ORDER BY empresa_id, arca_punto_venta, arca_tipo_cbte, arca_numero;

-- 10. Saldos contables acreedores actuales de las cuentas de pasivo.
SELECT c.empresa_id, c.id AS cuenta_id, c.codigo_completo, c.codigo, c.nombre,
       ROUND(COALESCE(SUM(CASE WHEN a.id IS NOT NULL THEN l.haber ELSE 0 END), 0), 2) AS haber,
       ROUND(COALESCE(SUM(CASE WHEN a.id IS NOT NULL THEN l.debe ELSE 0 END), 0), 2) AS debe,
       ROUND(COALESCE(SUM(CASE WHEN a.id IS NOT NULL THEN l.haber - l.debe ELSE 0 END), 0), 2) AS saldo_acreedor
FROM cuentas_contables c
LEFT JOIN asiento_lineas l ON l.cuenta_contable_id = c.id
LEFT JOIN asientos_contables a ON a.id = l.asiento_id
                              AND a.empresa_id = c.empresa_id
                              AND a.estado = 'confirmado'
WHERE c.tipo = 'pasivo'
GROUP BY c.empresa_id, c.id, c.codigo_completo, c.codigo, c.nombre
HAVING ABS(ROUND(COALESCE(SUM(CASE WHEN a.id IS NOT NULL THEN l.haber - l.debe ELSE 0 END), 0), 2)) > 0.01
ORDER BY c.empresa_id, c.codigo_completo, c.codigo;

-- 11. Diagnóstico de cuenta corriente de un CUIT. Reemplazar el CUIT para revisar otro cliente.
SELECT tc.empresa_id, tc.id AS tercero_cuenta_id, tc.numero_cliente, tc.activo,
       t.id AS tercero_id, t.cuit, t.razon_social,
       ROUND(COALESCE(SUM(m.importe_signed), 0), 2) AS saldo_movimientos
FROM tercero_cuentas tc
JOIN terceros t ON t.id = tc.tercero_id
LEFT JOIN cta_cte_movimientos m
  ON m.empresa_id = tc.empresa_id
 AND m.tercero_cuenta_id = tc.id
WHERE REGEXP_REPLACE(COALESCE(t.cuit, ''), '[^0-9]', '', 'g') = '30501077131'
GROUP BY tc.empresa_id, tc.id, tc.numero_cliente, tc.activo, t.id, t.cuit, t.razon_social
ORDER BY tc.empresa_id, tc.id;

-- 12. Comprobantes y aplicaciones para el CUIT del diagnóstico.
SELECT tc.empresa_id, tc.id AS tercero_cuenta_id,
       c.id AS comprobante_id, c.tipo, c.estado, c.fecha_emision, c.moneda, c.total,
       c.arca_tipo_cbte, c.arca_punto_venta, c.arca_numero, c.arca_cae,
       ROUND(COALESCE(SUM(CASE WHEN r.estado <> 'anulada' THEN ra.importe ELSE 0 END), 0), 2) AS aplicado_en_recibos
FROM tercero_cuentas tc
JOIN terceros t ON t.id = tc.tercero_id
JOIN comprobantes c ON c.facturar_cuenta_id = tc.id
LEFT JOIN recibo_aplicaciones ra ON ra.comprobante_id = c.id
LEFT JOIN recibos r ON r.id = ra.recibo_id
WHERE REGEXP_REPLACE(COALESCE(t.cuit, ''), '[^0-9]', '', 'g') = '30501077131'
GROUP BY tc.empresa_id, tc.id, c.id
ORDER BY tc.empresa_id, tc.id, c.fecha_emision, c.id;

-- 13. Movimientos firmados de cuenta corriente para el CUIT del diagnóstico.
SELECT tc.empresa_id, tc.id AS tercero_cuenta_id, m.id AS movimiento_id,
       m.fecha, m.tipo, m.moneda, m.cotizacion_ars, m.importe_signed,
       m.referencia_tipo, m.referencia_id, m.observacion
FROM tercero_cuentas tc
JOIN terceros t ON t.id = tc.tercero_id
JOIN cta_cte_movimientos m
  ON m.empresa_id = tc.empresa_id
 AND m.tercero_cuenta_id = tc.id
WHERE REGEXP_REPLACE(COALESCE(t.cuit, ''), '[^0-9]', '', 'g') = '30501077131'
ORDER BY tc.empresa_id, tc.id, m.fecha, m.id;

ROLLBACK;
