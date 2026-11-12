# Prompts para generar y mantener el testing con IA

Este archivo es la parte "IA" de la propuesta: los prompts exactos para que un
alumno (o el profesor) le pida a una herramienta de IA que construya, extienda y
trieje las pruebas de **su** proyecto. Funciona con cualquier asistente de
código (Claude Code, Cursor, Copilot, ChatGPT con archivos, etc.).

La idea central: **la IA redacta, la base de datos dictamina.** El agente propone
los casos y las correcciones; el arnés ejecuta y da el veredicto. La persona
revisa y aprueba.

---

## Prompt 1 — Generar el arnés desde el esquema (proyecto nuevo)

> Actúa como ingeniero de QA de bases de datos. Necesito un arnés de testing en
> PHP sin dependencias externas (nada de composer ni PHPUnit) para este proyecto.
>
> Fuentes de verdad, en este orden:
> 1. `Base_de_datos.txt` o `database_setup.sql` (el esquema y las reglas).
> 2. Las vistas SQL del proyecto (son la especificación del negocio).
> 3. El código PHP de las vistas y los `includes/` (reglas de cálculo y control de acceso).
>
> Entregables:
> - `tests/Harness.php`: clase con `assertTrue`, `assertEquals`, `assertGreaterThan`,
>   `check(nombre, callable)`, `skip`, y helpers `rows/one/scalar`. Cada resultado
>   guarda suite, grupo, nombre, estado y detalle.
> - `tests/run.php`: ejecuta `tests/suites/*.php` en orden, imprime el resultado,
>   escribe `tests/reports/resultado_<fecha>.json` y `.md`, y devuelve código de
>   salida 1 si hay fallos.
> - Una suite por área: esquema, reglas de negocio, migraciones, dominio,
>   lógica pura y autorización.
>
> Reglas:
> - Cada aserción expresa una invariante real del negocio y se recalcula desde las
>   tablas base; no copies el valor de una vista y lo compares contra sí mismo.
> - El detalle del fallo debe decir cuántos registros fallan y un ejemplo.
> - Las consultas son de lectura. Si hace falta un fixture, va dentro de una
>   transacción con `ROLLBACK` en `finally`.
> - Una suite de migraciones debe crear su propia base descartable y destruirla
>   al final; nunca toca la base de la aplicación.
> - No inventes reglas: si una invariante no está en el esquema ni en el código,
>   no la asserts.

## Prompt 2 — Extender una suite con el modelo nuevo

> Acabo de agregar al proyecto la tabla/columna/función X (te paso el SQL o el
> diff). Escribí las aserciones que deben respaldar su comportamiento:
> - qué NO puede ocurrir (huérfanos, duplicados, importes negativos);
> - qué invariante debe cumplirse siempre (ej. el total siempre igual a la suma
>   de las partes, redondeos, tops);
> - qué debe cambiar al modificar un dato de entrada.
>
> Usá el estilo del arnés existente (`$h->group`, `$h->assertTrue`, `$h->check`)
> y agregá los casos a la suite correcta, no a una nueva.

## Prompt 3 — Triaje de fallos (el paso que más tiempo ahorra)

> Te paso el reporte de testing en JSON (`tests/reports/resultado_*.json`) y el
> código del proyecto. Para cada FALLA:
> 1. Decidí si es un **bug del código** o un **bug del test**, y justificá con
>    evidencia del esquema y del código.
> 2. Si es bug del código: propongá el cambio mínimo (diff), sin reescribir la
>    suite y sin desactivar la aserción.
> 3. Si es bug del test: corregí la aserción y decí por qué la original era
>    incorrecta.
> 4. Si es un dato sucio del entorno: proponé el script de corrección de datos.
>
> Priorizá por impacto: primero lo que rompe el cálculo de horas o el acceso a
> datos, después lo cosmético.

## Prompt 4 — Auditoría de seguridad y permisos (para la entrega final)

> Revisá el proyecto como un auditor. Buscá y verificá con evidencia:
> - vistas que exponen datos de todos pero deberían acotarse al usuario;
> - páginas de administración que no exigen rol de personal;
> - salidas de variables sin escapar (XSS) o SQL construido por concatenación;
> - contraseñas guardadas sin `password_hash`;
> - archivos subidos por el usuario sin validar tipo ni tamaño.
>
> Para cada hallazgo: archivo y línea, por qué es un riesgo, y el arreglo mínimo.
> Escribí además una suite de autorización que verifique estructuralmente estos
> puntos, para que no se rompan en el futuro.

## Prompt 5 — Plan de testing para un proyecto nuevo (Base de Datos 2)

> Este es el esquema de mi proyecto nuevo: [pegar DDL]. Las reglas del negocio son:
> [pegar en texto]. Escribí el plan de testing antes de escribir código:
> - 10 a 15 invariantes que el sistema debe cumplir siempre;
> - 3 a 5 casos que hoy fallan (los que la base de datos no impide y el código
>   debería);
> - qué se valida con una aserción de SQL y qué con una prueba de función PHP;
> - qué datos de prueba conviene sembrar para ejercitar los caminos.
>
> Después generá las suites correspondientes con el mismo arnés.

---

## Por qué esto recorta tiempos (medido en este proyecto)

| Momento | Sin arnés | Con arnés + IA |
| --- | --- | --- |
| Instalar el proyecto en una base limpia | Manual, ~30 min, sin garantía | 1 comando, verificado |
| Detectar que una migración no es idempotente | Al próximo deploy, en producción | En la suite, antes del deploy |
| Detectar una fórmula mal calculada | Revisando a ojo una tabla | Un assert que recalcula la fórmula |
| Detectar una fuga entre usuarios | Probando con dos cuentas a mano | Suite de autorización estructural |
| Cambiar el esquema | Miedo a romper algo | Se corre el arnés antes y después |

La IA acelera la **redacción** de los casos (que es la parte tediosa) y el
**diagnóstico** de los fallos (que es la parte lenta). Lo que no se delega es el
veredicto: lo da la base de datos ejecutando los casos.
