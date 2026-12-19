# Reportes (Bitácora 0.4.0)

Cálculos de `Support/Reportes.php`: clase pura (sin Laravel ni acceso a disco) que
trabaja sobre los elementos de `Almacen::indice()`.

## Definiciones

- **Duración** = `segundos` del incidente: suma de sus intervalos apertura→cierre. El tiempo entre un cierre y una reapertura no cuenta; las notas no cuentan.
- **MTTR** media y mediana: solo incidentes **cerrados**. Los abiertos se cuentan aparte, con su antigüedad, y nunca entran en el promedio.
- **Período**: un incidente pertenece a la fecha de su **apertura** (`abierto`), igual que al mes. Rango `desde`/`hasta` inclusive, por día.
- **Por equipo**: un incidente con N equipos suma 1 incidente y su duración completa a **cada** uno; por eso la suma por equipo puede superar el total. Se indica en la pantalla y en el CSV.
- **Por causa**: la del último cierre; abiertos en `(abierto)`.
- Duración negativa o imposible: se excluye del cálculo y se informa en `excluidos`.

## API

```php
Reportes::calcular(array $indice, ?string $desde=null, ?string $hasta=null, ?string $ahora=null): array
Reportes::csv(array $indice, ?string $desde=null, ?string $hasta=null): string
Reportes::humano(?int $segundos): string
Reportes::fecha(?string $texto): ?string
```

### `calcular()`

Devuelve:

```php
[
  'desde' => ?string, 'hasta' => ?string,          // fechas validadas o null si no sirven
  'total' => int, 'cerrados' => int, 'abiertos' => int,
  'media' => ?int, 'mediana' => ?int,               // segundos enteros; null si no hay cerrados
  'maximo' => ['codigo' => string, 'segundos' => int] | null,
  'suma' => int,
  'por_causa'  => [['nombre', 'incidentes', 'cerrados', 'suma', 'media', 'mediana']],
  'por_equipo' => [['id', 'nombre', 'incidentes', 'cerrados', 'suma', 'media', 'mediana']],
  'por_mes'    => [['mes' => 'YYYY-MM', 'incidentes', 'cerrados', 'suma', 'media', 'mediana']],
  'abiertos_lista' => [['codigo', 'titulo', 'abierto', 'antiguedad']], // segundos
  'excluidos' => [codigos],
]
```

Decisiones:

- `desde`/`hasta` se validan con `fecha()`; un valor inválido se ignora (queda `null` en la respuesta). Si `desde > hasta` el resultado no incluye incidentes.
- `ahora` (por defecto la hora actual) fija la antigüedad de los abiertos. Un abierto con `abierto` posterior a `ahora` es imposible y va a `excluidos`.
- `total`, `cerrados` y `abiertos` cuentan todos los incidentes del período, incluidos los excluidos. Los excluidos no entran en `suma`, `media`, `mediana`, `maximo`, `abiertos_lista`, `por_causa`, `por_equipo` ni `por_mes`.
- La duración se recalcula desde `intervalos` (un intervalo con cierre anterior a la apertura o con fecha inválida excluye el incidente); si no hay intervalos se usa `segundos`. Un cierre con duración nula o negativa también se excluye.
- Causa: para cerrados, la del último cierre; si falta o está vacía, `Sin clasificar`. Todos los abiertos (también los reabiertos con causa previa) van a `(abierto)`.
- `incidentes` cuenta todos los del grupo (abiertos y cerrados); `cerrados`, `suma`, `media` y `mediana` solo usan los cerrados incluidos. `media` y `mediana` son `null` si el grupo no tiene cerrados.
- Mediana: con cantidad impar, el valor central; con cantidad par, el promedio de las dos centrales redondeado a entero.
- `maximo`: en empate gana el primero por código.
- `abiertos_lista`: de mayor a menor antigüedad; en empate, por código.
- `por_causa` y `por_equipo`: de mayor a menor `suma`; empatan a `incidentes` y después por nombre (equipo: por `id`). Un mismo `id` de equipo con distintos nombres conserva el último nombre no vacío.
- `por_mes`: cronológico, desde el primer hasta el último mes con incidentes incluidos, rellenando con filas vacías (`incidentes` 0, `suma` 0, `media`/`mediana` `null`) los meses intermedios. Sin incidentes incluidos devuelve `[]`.

### `csv()`

- UTF-8 con BOM, separador coma, comillas dobles según RFC 4180 (se doblan las comillas internas y se entrecomilla lo que tiene coma, comilla, CR o LF), fin de línea CRLF.
- Columnas: `codigo,estado,titulo,causa,abierto,cerrado,duracion_segundos,duracion_horas,equipos,n_entradas`.
- Una fila por incidente del período (incluidos los excluidos), ordenadas por `abierto` y después por `codigo`.
- `causa`: la del último cierre o `Sin clasificar`; abiertos en `(abierto)`.
- `duracion_segundos` y `duracion_horas`: vacías si el incidente está abierto o si su duración es imposible. `duracion_horas` con dos decimales y punto decimal.
- `equipos`: nombres únicos separados por `; `.
- **Neutralización de fórmulas**: toda celda que empieza con `=`, `+`, `-`, `@`, tabulador o CR se antepone con `'`. La pantalla y el CSV que se exporte deben advertir que la suma por equipo puede superar el total porque un incidente suma completo a cada equipo.

### `humano()`

- `null` o negativo → `—`.
- Menos de 30 segundos: `< 1 min`.
- Menos de una hora: minutos redondeados (`58 min`); el redondeo que llega a 60 se normaliza a `1 h`.
- Menos de un día: `X h`, `X h Y min` (minutos redondeados; 60 se normaliza a una hora más).
- Un día o más: `X d`, `X d Y h` (horas redondeadas; 24 se normaliza a un día más).

### `fecha()`

Valida estrictamente `Y-m-d` con `checkdate` (rechaza `2026-02-30`, `2026-1-1`, fechas con hora o vacías) y devuelve el mismo texto o `null`.
