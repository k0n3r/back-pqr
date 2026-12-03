# Configuración

## Pasos post-despliegue

Pasos a ejecutar a mano en cada cliente al actualizar el módulo, **después** de desplegar el código y de
correr `doctrine:migrations:migrate`. Ninguno corre solo con las migraciones. Cada paso indica desde qué
fecha aplica, para saber si el cliente ya lo tiene.

### 1. Corregir el origen de las copias internas de respuestas PQR (2026-12-01)

Aplica a todo cliente que actualizó PQR desde el 2026-06-04. Entre esa fecha y este fix, al radicar una
respuesta PQR con `copia_interna` diligenciado, la transferencia `COPIA` quedaba con
`buzon_salida.origen = idfuncionario` en vez de `funcionario_codigo` (detalle en
[changelog.md](changelog.md), 2026-12-01).

Correr **después** de desplegar el fix: si se corre antes, las respuestas radicadas en el intermedio
vuelven a quedar con el origen errado y hay que repetirlo. Es idempotente: una fila corregida ya no cumple
`bs.origen = f.idfuncionario`, así que una segunda ejecución no toca nada.

La consulta se ancla en el registro de `pqr_history` tipo 3 (`PqrHistory::TIPO_RESPUESTA`) que el mismo
`afterRad()` crea con el `idfuncionario` del usuario que radicó. La condición
`f.funcionario_codigo <> f.idfuncionario` descarta a los usuarios en los que ambos valores coinciden (sus
filas ya estaban bien). La ventana de 10 minutos sobre `h.fecha` deja solo la `COPIA` creada en esa misma
radicación: el núcleo también crea filas `COPIA` sobre el mismo documento (distribución, paquetes), y sin
la ventana una de ellas podría reescribirse por error si el `funcionario_codigo` de quien la creó coincide
con el `idfuncionario` de quien radicó la respuesta.

Sintaxis MySQL (`UPDATE ... JOIN`). En SQL Server u Oracle hay que escribir el equivalente con los mismos
`JOIN` y condiciones.

```sql
-- Cuántas filas se van a corregir (0 = no hay nada que hacer en este cliente)
SELECT COUNT(*) AS filas_a_corregir
FROM buzon_salida bs
JOIN ft_pqr_respuesta r ON r.documento_iddocumento = bs.archivo_idarchivo
JOIN pqr_history h ON h.idfk = r.idft_pqr_respuesta AND h.tipo = 3
JOIN funcionario f ON f.idfuncionario = h.fk_funcionario
WHERE bs.nombre = 'COPIA'
  AND bs.fecha BETWEEN h.fecha AND h.fecha + INTERVAL 10 MINUTE
  AND bs.origen = f.idfuncionario
  AND f.funcionario_codigo <> f.idfuncionario;

-- Corrección
UPDATE buzon_salida bs
JOIN ft_pqr_respuesta r ON r.documento_iddocumento = bs.archivo_idarchivo
JOIN pqr_history h ON h.idfk = r.idft_pqr_respuesta AND h.tipo = 3
JOIN funcionario f ON f.idfuncionario = h.fk_funcionario
SET bs.origen = f.funcionario_codigo
WHERE bs.nombre = 'COPIA'
  AND bs.fecha BETWEEN h.fecha AND h.fecha + INTERVAL 10 MINUTE
  AND bs.origen = f.idfuncionario
  AND f.funcionario_codigo <> f.idfuncionario;
```
