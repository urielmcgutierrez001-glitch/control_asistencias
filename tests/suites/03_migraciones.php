<?php
/**
 * Suite 03 - Migraciones: instalacion limpia e idempotencia.
 *
 * Crea una base DESCARTABLE, ejecuta database_setup.sql y todas las
 * migraciones del repo, y verifica que el esquema resultante sea el esperado.
 * Al terminar (pase o falle) destruye esa base. Jamás toca la base de la app.
 *
 * Solo se ejecuta en local: en hosting no hay permiso para crear bases.
 */
return function (Harness $h) {

    $h->group('Instalacion limpia');

    if (getenv('DB_HOST')) {
        $h->skip('Suite de migraciones', 'Solo local (en hosting no se puede crear una base de pruebas)');
        return;
    }

    $appDb = $h->db()->query('SELECT DATABASE()')->fetchColumn();
    $testDb = 'ccdb_harness_test';

    // Guarda por seguridad: nunca debe ser la base de la app
    if ($testDb === $appDb || strpos($testDb, 'harness_test') === false) {
        $h->assertTrue(false, 'Nombre de base de pruebas seguro', "nombre invalido: {$testDb}");
        return;
    }

    $dsn = 'mysql:host=localhost;port=3306;charset=utf8mb4';
    // Buffered queries: los guards de migracion usan SET ... = IF((SELECT ...))
    // que dejan un juego de resultados abierto; sin buffering, el siguiente
    // EXECUTE falla con "Cannot execute queries while other unbuffered queries are active".
    $root = new PDO($dsn, 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    ]);

    $pdoTest = null;
    try {
        $root->exec("DROP DATABASE IF EXISTS `{$testDb}`");
        $root->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdoTest = new PDO("mysql:host=localhost;port=3306;dbname={$testDb};charset=utf8mb4", 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]);
        $h->assertTrue(true, 'Se creo la base de pruebas descartable', $testDb);

        // --- database_setup.sql ---
        $setup = file_get_contents(__DIR__ . '/../../database_setup.sql');
        $sentencias =splitSql($setup);
        $omitidas = 0;
        $errores = [];
        $ejecutadas = 0;
        foreach ($sentencias as $sql) {
            $sql = trim($sql);
            if ($sql === '') {
                continue;
            }
            if (preg_match('/^CREATE\s+DATABASE/i', $sql) || preg_match('/^USE\s+/i', $sql) || preg_match('/^DROP\s+DATABASE/i', $sql)) {
                $omitidas++;
                continue;
            }
            try {
                ejecutar($pdoTest, $sql);
                $ejecutadas++;
            } catch (Throwable $e) {
                $errores[] = substr(preg_replace('/\s+/', ' ', $sql), 0, 70) . ' -> ' . $e->getMessage();
            }
        }
        $h->assertTrue(count($errores) === 0, 'database_setup.sql se ejecuta sin errores', implode(' | ', array_slice($errores, 0, 3)));
        $h->assertGreaterThan(30, $ejecutadas, 'Sentencias aplicadas del setup');
        $h->assertEquals(2, $omitidas, 'Se omitieron CREATE DATABASE y USE (la base de pruebas ya existe)');

        // --- objetos esperados ---
        $tablas = $pdoTest->query("SELECT table_name FROM information_schema.tables
            WHERE table_schema = '" . $testDb . "' AND table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
        $h->assertGreaterThan(19, count($tablas), 'Tablas creadas por el setup');

        $esperadas = ['roles', 'usuarios', 'pasantes', 'procesos', 'proceso_dias', 'asistencias',
            'sanciones', 'notificaciones', 'certificaciones', 'turnos', 'modalidades', 'solicitudes_modalidad'];
        $faltan = [];
        foreach ($esperadas as $t) {
            if (!in_array($t, $tablas, true)) {
                $faltan[] = $t;
            }
        }
        $h->assertTrue(empty($faltan), 'Estan todas las tablas del nucleo', $faltan ? 'faltan: ' . implode(', ', $faltan) : '');

        $vista = $pdoTest->query("SELECT COUNT(*) FROM information_schema.views
            WHERE table_schema = '" . $testDb . "' AND table_name = 'vista_horas_proceso'")->fetchColumn();
        $h->assertEquals(1, (int)$vista, 'La vista de horas se creo');

        $col = $pdoTest->query("SHOW COLUMNS FROM asistencias LIKE 'fuera_horario'")->fetch();
        $h->assertTrue((bool)$col, 'asistencias.fuera_horario existe tras el setup');

        $h->group('Migraciones e idempotencia');

        $migraciones = glob(__DIR__ . '/../../migracion_*.sql');
        sort($migraciones);
        $h->assertGreaterThan(3, count($migraciones), 'El repo tiene migraciones para verificar');

        foreach ($migraciones as $archivo) {
            $nombre = basename($archivo);
            $sql = file_get_contents($archivo);

            // primera pasada
            $err1 = [];
            foreach (splitSql($sql) as $sent) {
                $sent = trim($sent);
                if ($sent === '') {
                    continue;
                }
                try {
                    ejecutar($pdoTest, $sent);
                } catch (Throwable $e) {
                    $err1[] = $e->getMessage();
                }
            }
            $h->assertTrue(count($err1) === 0, "{$nombre} se aplica sin errores", implode(' | ', array_slice($err1, 0, 2)));

            // segunda pasada: debe ser idempotente (no romper)
            $err2 = [];
            foreach (splitSql($sql) as $sent) {
                $sent = trim($sent);
                if ($sent === '') {
                    continue;
                }
                try {
                    ejecutar($pdoTest, $sent);
                } catch (Throwable $e) {
                    $err2[] = $e->getMessage();
                }
            }
            $h->assertTrue(count($err2) === 0, "{$nombre} es idempotente (se puede correr dos veces)", implode(' | ', array_slice($err2, 0, 2)));
        }

        $h->group('Esquema final esperado');

        $final = [];
        foreach (['proceso_dias', 'notificaciones', 'certificaciones'] as $t) {
            $n = $pdoTest->query("SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = '" . $testDb . "' AND table_name = '" . $t . "'")->fetchColumn();
            $final[$t] = (int)$n;
        }
        $h->assertEquals(1, $final['proceso_dias'], 'proceso_dias existe al final');
        $h->assertEquals(1, $final['notificaciones'], 'notificaciones existe al final');
        $h->assertEquals(1, $final['certificaciones'], 'certificaciones existe al final');

        $nulo = $pdoTest->query("SELECT IS_NULLABLE FROM information_schema.columns
            WHERE table_schema = '" . $testDb . "' AND table_name = 'certificaciones' AND column_name = 'emitido_por'")->fetchColumn();
        $h->assertEquals('YES', (string)$nulo, 'certificaciones.emitido_por admite NULL (certificado del sistema)');

        $notifProc = $pdoTest->query("SHOW COLUMNS FROM notificaciones LIKE 'id_proceso'")->fetch();
        $h->assertTrue((bool)$notifProc, 'notificaciones.id_proceso existe al final');

        // La vista debe seguir funcionando con el esquema nuevo
        $v = $pdoTest->query("SELECT COUNT(*) FROM vista_horas_proceso")->fetchColumn();
        $h->assertTrue(is_numeric($v), 'La vista de horas es consultable tras migrar', "filas: {$v}");

    } catch (Throwable $e) {
        $h->assertTrue(false, 'La suite de migraciones se ejecuto completa', 'Excepcion: ' . $e->getMessage());
    } finally {
        try {
            $root->exec("DROP DATABASE IF EXISTS `{$testDb}`");
            $h->assertTrue(true, 'La base de pruebas fue destruida', $testDb);
        } catch (Throwable $e) {
            $h->assertTrue(false, 'La base de pruebas fue destruida', $e->getMessage());
        }
    }
};

/**
 * Ejecuta una sentencia y consume su juego de resultados.
 *
 * Necesario porque los guards de migracion ejecutan "SELECT 1" como rama
 * no-op: si ese resultado queda abierto, la siguiente sentencia falla con
 * "Cannot execute queries while other unbuffered queries are active".
 */
function ejecutar(PDO $pdo, string $sql): void
{
    $stmt = $pdo->query($sql);
    if ($stmt !== false) {
        $stmt->fetchAll();
    }
}

/**
 * Divide un archivo SQL en sentencias, quitando comentarios de linea.
 */
function splitSql(string $sql): array
{
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $partes = [];
    foreach (explode(';', $sql) as $p) {
        $p = trim($p);
        if ($p !== '') {
            $partes[] = $p;
        }
    }
    return $partes;
}
