# Arnés de testing — Sistema CCDB

Testing automatizado **sin dependencias**: no hay composer, no hay PHPUnit, no hay CI.
Solo PHP 8.1+ con `pdo_mysql`, que es lo que cualquier estudiante ya tiene en XAMPP.

```bash
php tests/run.php            # todas las suites
php tests/run.php 02         # solo la suite cuyo nombre contiene "02"
php tests/run.php esquema    # por texto
```

Código de salida: `0` todo verde · `1` hay fallos · `2` error de entorno (no hay base).

Cada corrida deja evidencia en `tests/reports/resultado_<fecha>.json` y `.md`:
ese archivo es el que se le pasa a la IA para que triaje los fallos.

## Qué cubre cada suite

| Suite | Objeto | Tipo de verificación |
| --- | --- | --- |
| `01_esquema` | Integridad del esquema | Cada FK sin huérfanas (recorre `information_schema`, no lista fija), unicidad, CHECK de turnos y días, existencia de vista y columnas clave |
| `02_reglas_negocio` | Fórmulas de horas | Recalcula desde las tablas base y compara con `vista_horas_proceso`; topes, signos y meta de días de PG |
| `03_migraciones` | Instalación e idempotencia | Crea una base descartable, corre `database_setup.sql` y todas las migraciones **dos veces**, y verifica el esquema final |
| `04_dominio` | Coherencia del negocio | Procesos sin horario, notificaciones huérfanas, certificados sin meta cumplida, solicitudes incompletas |
| `05_logica` | Funciones PHP puras | `reglaAtraso`, `fechaEntregaSancion` y las ventanas de marcado con fixtures y `ROLLBACK` |
| `06_autorizacion` | Acceso y prácticas seguras | Vistas de staff exigen `requireStaff`, el pasante está acotado a su proceso, no hay `eval`/`exec`, contraseñas con `password_hash` |

## Cómo agregar un caso

Una suite es un archivo en `tests/suites/` que devuelve una función:

```php
<?php
return function (Harness $h) {
    $h->group('Mi grupo');
    $h->assertTrue(
        $h->scalar("SELECT COUNT(*) FROM procesos WHERE estado = 'EN_CURSO'") > 0,
        'Hay procesos en curso'
    );
    $h->check('Detalle que explica el fallo', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM tabla WHERE condicion");
        return $n === 0 ? true : "{$n} filas incumplen la regla";
    });
};
```

Reglas que hacen que esto sirva:

1. **Una aserción = una invariante real.** Si no podés explicar qué se rompe, no es un test.
2. **El detalle del fallo es evidencia.** Que diga cuántos registros fallan y un ejemplo.
3. **Nunca se afloja una aserción para que pase.** Un FALLA es información: o bug del código, o bug del test.
4. **Las consultas son de lectura.** Lo único que escribe son fixtures dentro de una transacción con `ROLLBACK` en `finally`.
5. **Las invariantes se recalcan, no se copian.** Para verificar la vista de horas, el test rehace la fórmula con SQL propio y compara.

## Reglas de seguridad de la suite 03

- Solo corre en local: si existe la variable `DB_HOST` (hosting) se salta.
- Crea `ccdb_harness_test` y la destruye al terminar, pase o falle.
- Nunca toca la base de la app: el nombre de la base de pruebas se valida contra un patrón antes de crearla.

## Limitaciones conocidas

- No hay pruebas de interfaz (no se abre el navegador): el arnés verifica datos y estructura, no el HTML renderizado.
- Las verificaciones de autorización son **estructurales** (miran el código), no ejecutan un login real.
- El estado de las pruebas depende de los datos de la base: si un proyecto tiene datos sucios, el FALLA es del proyecto, no del arnés.
