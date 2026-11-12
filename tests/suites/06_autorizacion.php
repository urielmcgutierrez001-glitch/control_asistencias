<?php
/**
 * Suite 06 - Control de acceso y practica de codigo segura.
 *
 * Suite estructural: lee los archivos del proyecto y no consulta la base.
 * Los hallazgos se reportan como archivo y linea para que sean ubicables.
 */
return function (Harness $h) {

    $raiz = realpath(__DIR__ . '/../../');

    // Listado de archivos PHP del proyecto (excluye .git, vendor y reports).
    $listarPhp = function () use ($raiz) {
        $lista = [];
        if ($raiz === false) {
            return $lista;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $f) {
            if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') {
                continue;
            }
            $ruta = $f->getPathname();
            $rel = str_replace('\\', '/', substr($ruta, strlen($raiz) + 1));
            if (preg_match('#(^|/)(\.git|vendor|reports)(/|$)#', $rel)) {
                continue;
            }
            if (realpath($ruta) === realpath(__FILE__)) {
                continue; // esta misma suite contiene los patrones que busca
            }
            $lista[$rel] = $ruta;
        }
        ksort($lista);
        return $lista;
    };

    $leer = function (string $rel) use ($raiz) {
        $ruta = $raiz . '/' . $rel;
        if (!is_file($ruta)) {
            return null;
        }
        return (string)file_get_contents($ruta);
    };

    $h->group('Control de acceso');

    // Vistas que solo puede usar el personal (administrador o personal).
    $vistasPersonal = [
        'views/asistencias/registrar_qr.php',
        'views/modalidades/asignar.php',
        'views/modalidades/editar_solicitud.php',
        'views/modalidades/index.php',
        'views/reportes/estadisticas.php',
        'views/pasantes/nuevo.php',
        'views/pasantes/credencial_qr.php',
        'views/pasantes/index.php',
        'views/tutores/index.php',
        'views/modalidades/turnos.php',
        'views/tutores/nuevo.php',
        'views/pasantes/editar.php',
    ];

    // Vistas compartidas: el personal las ve completas y el pasante solo la suya.
    // No pueden exigir requireStaff, pero su lectura debe estar acotada.
    $vistasCompartidas = [
        'views/sanciones/index.php',
    ];

    // Vistas restringidas a administradores: admiten requireRole o requireStaff.
    $vistasAdmin = [
        'views/usuarios/index.php',
    ];

    foreach ($vistasPersonal as $rel) {
        $h->check("{$rel} exige Auth::requireStaff()", function () use ($leer, $rel) {
            $contenido = $leer($rel);
            if ($contenido === null) {
                return 'el archivo no existe';
            }
            if (strpos($contenido, 'Auth::requireStaff(') !== false) {
                return true;
            }
            return strpos($contenido, 'Auth::requireLogin(') !== false
                ? 'la vista se abre con Auth::requireLogin() y no con Auth::requireStaff()'
                : 'la vista no exige ningún rol de personal';
        });
    }

    foreach ($vistasAdmin as $rel) {
        $h->check("{$rel} exige un rol restringido (requireRole o requireStaff)", function () use ($leer, $rel) {
            $contenido = $leer($rel);
            if ($contenido === null) {
                return 'el archivo no existe';
            }
            if (strpos($contenido, 'Auth::requireStaff(') !== false || strpos($contenido, 'Auth::requireRole(') !== false) {
                return true;
            }
            return 'la vista no exige ningún rol restringido';
        });
    }

    $h->check('Ninguna vista de solo personal se abre con requireLogin sin requireStaff', function () use ($leer, $vistasPersonal, $vistasAdmin) {
        $malas = [];
        foreach (array_merge($vistasPersonal, $vistasAdmin) as $rel) {
            $contenido = $leer($rel);
            if ($contenido === null) {
                continue;
            }
            if (strpos($contenido, 'Auth::requireLogin(') !== false && strpos($contenido, 'Auth::requireStaff(') === false) {
                $malas[] = $rel;
            }
        }
        return $malas ? implode(', ', $malas) : true;
    });

    // Una vista compartida no puede filtrar por rol: tiene que acotar por proceso.
    foreach ($vistasCompartidas as $rel) {
        $h->check("{$rel} acota la lectura a los procesos del usuario", function () use ($leer, $rel) {
            $contenido = $leer($rel);
            if ($contenido === null) {
                return 'el archivo no existe';
            }
            if (strpos($contenido, 'procesosPropios') !== false || strpos($contenido, 'Auth::isPasante') !== false) {
                return true;
            }
            return 'no acota por proceso: el pasante vería sanciones ajenas';
        });

        $h->check("{$rel} protege las acciones de escritura del personal", function () use ($leer, $rel) {
            $contenido = $leer($rel);
            if ($contenido === null) {
                return 'el archivo no existe';
            }
            if (strpos($contenido, 'Auth::isStaff()') !== false) {
                return true;
            }
            return 'no verifica el rol del personal antes de registrar o cerrar sanciones';
        });
    }

    // Vistas accesibles por el pasante: deben acotar el alcance a lo propio.
    $vistasPasante = [
        'views/asistencias/historial.php',
        'views/modalidades/reporte_avance.php',
        'views/asistencias/progreso_horas.php',
        'views/certificaciones/certificado.php',
    ];

    foreach ($vistasPasante as $rel) {
        $h->check("{$rel} acota el alcance a los procesos propios", function () use ($leer, $rel) {
            $contenido = $leer($rel);
            if ($contenido === null) {
                return 'el archivo no existe';
            }
            if (strpos($contenido, 'procesosPropios') !== false || strpos($contenido, 'Auth::isPasante') !== false) {
                return true;
            }
            return 'no usa procesosPropios() ni Auth::isPasante(): el pasante ve datos ajenos';
        });
    }

    $h->group('Práctica de código segura');

    $h->check('No se usan funciones de ejecución de código arbitrario', function () use ($listarPhp) {
        // Se ignoran las llamadas a métodos (por ejemplo $db->exec() de PDO):
        // son operaciones de base de datos, no ejecución de comandos.
        $patron = '/(?<![>:$\w])(eval|extract|shell_exec|exec|system|passthru|popen|proc_open)\s*\(/i';
        $hits = [];
        foreach ($listarPhp() as $rel => $ruta) {
            $lineas = file($ruta, FILE_IGNORE_NEW_LINES);
            foreach ($lineas as $i => $linea) {
                if (preg_match($patron, $linea, $m)) {
                    $hits[] = "{$rel}:" . ($i + 1) . " usa {$m[1]}()";
                }
            }
        }
        return $hits ? implode(' | ', $hits) : true;
    });

    $h->check('Ninguna vista imprime $_GET o $_POST sin escapar', function () use ($listarPhp) {
        $dudosos = [];
        foreach ($listarPhp() as $rel => $ruta) {
            $lineas = file($ruta, FILE_IGNORE_NEW_LINES);
            foreach ($lineas as $i => $linea) {
                if (!preg_match('/<\?=.*\$_(GET|POST)/', $linea)) {
                    continue;
                }
                if (!preg_match('/<\?=(.*?)\?>/', $linea, $m)) {
                    $dudosos[] = "{$rel}:" . ($i + 1) . ' salida sin cierre ?>';
                    continue;
                }
                $expr = $m[1];
                if (stripos($expr, 'htmlspecialchars') !== false || strpos($expr, '(int)') !== false) {
                    continue;
                }
                // Un superglobal usado SOLO como argumento de una funcion
                // (in_array, empty, isset, count...) no se imprime: es seguro.
                if (superglobalSoloComoArgumento($expr)) {
                    continue;
                }
                $dudosos[] = "{$rel}:" . ($i + 1) . ' -> ' . trim($linea);
            }
        }
        return $dudosos ? implode(' | ', $dudosos) : true;
    });

    $h->check('Las inserciones de usuarios guardan la contraseña con password_hash', function () use ($listarPhp) {
        $malos = [];
        foreach ($listarPhp() as $rel => $ruta) {
            $contenido = (string)file_get_contents($ruta);
            if (!preg_match('/INSERT\s+INTO\s+usuarios/i', $contenido)) {
                continue;
            }
            if (!preg_match('/password_hash\s*\(/', $contenido)) {
                $malos[] = $rel;
            }
        }
        return $malos ? implode(', ', $malos) : true;
    });

    $h->check('El inicio de sesión verifica la contraseña con password_verify', function () use ($leer) {
        $contenido = $leer('config/auth.php');
        if ($contenido === null) {
            return 'no se encontró config/auth.php';
        }
        return strpos($contenido, 'password_verify(') !== false
            ? true
            : 'config/auth.php no verifica la contraseña con password_verify()';
    });
};

/**
 * True si cada aparición de $_GET / $_POST está usada como argumento
 * (precedida de "(" o ",") y no como valor que se imprime o concatena.
 */
function superglobalSoloComoArgumento(string $expr): bool
{
    if (!preg_match_all('/\$_(GET|POST|REQUEST)\b/', $expr, $mm, PREG_OFFSET_CAPTURE)) {
        return true;
    }
    foreach ($mm[0] as $aparicion) {
        $pos = $aparicion[1];
        $previo = rtrim(substr($expr, 0, $pos));
        if ($previo === '') {
            return false; // el superglobal es el valor que se imprime
        }
        // Un cast de tipo antes del superglobal sigue siendo un argumento:
        // (array)$_POST['x']
        $previo = preg_replace('/\((array|int|integer|string|bool|boolean|float|double)\)$/i', '', $previo);
        $previo = rtrim($previo);
        if ($previo === '') {
            return false;
        }
        $ultimo = substr($previo, -1);
        if ($ultimo !== '(' && $ultimo !== ',') {
            return false; // concatenacion o asignacion: puede filtrar el valor
        }
    }
    return true;
}
