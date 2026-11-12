<?php
/**
 * Harness de testing para Sistema CCDB - sin dependencias externas.
 *
 * Diseñado para ser leído (y completado) por una IA: cada suite es un archivo
 * en tests/suites/ que devuelve una función que recibe este Harness.
 *
 * Contrato de una suite:
 *
 *   return function (Harness $h) {
 *       $h->group('Integridad referencial');
 *       $h->assertTrue($h->scalar('SELECT COUNT(*) FROM x') === 0, 'No hay filas x');
 *       $h->check('Cada FK tiene padre', function () use ($h) {
 *           $n = $h->scalar('SELECT COUNT(*) FROM y WHERE fk IS NULL');
 *           return $n === 0 ? true : "{$n} filas sin padre";
 *       });
 *   };
 *
 * Estados: PASS, FAIL, SKIP. Todo FAIL es un hallazgo real (código o test).
 */
class Harness
{
    public const STATUS_PASS = 'PASS';
    public const STATUS_FAIL = 'FAIL';
    public const STATUS_SKIP = 'SKIP';

    /** @var array<int, array{suite:string,group:string,name:string,status:string,detail:string,ms:float}> */
    public array $results = [];

    public string $suite = '';
    public string $group = '';

    private PDO $db;
    private float $startedAt;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->startedAt = microtime(true);
    }

    public function db(): PDO
    {
        return $this->db;
    }

    public function suite(string $name): void
    {
        $this->suite = $name;
        $this->group = '';
    }

    public function group(string $name): void
    {
        $this->group = $name;
    }

    /**
     * Ejecuta un chequeo. La función puede devolver:
     *   true            -> PASS
     *   string          -> FAIL con ese detalle
     *   ['ok'=>bool,'detail'=>string]
     *   null            -> FAIL sin detalle
     * Si lanza excepción, la excepción es el detalle del FAIL.
     */
    public function check(string $name, callable $fn): bool
    {
        $t0 = microtime(true);
        try {
            $r = $fn();
            if (is_array($r)) {
                $ok = !empty($r['ok']);
                $detail = (string)($r['detail'] ?? '');
            } elseif (is_bool($r)) {
                $ok = $r;
                $detail = '';
            } elseif ($r === null) {
                $ok = false;
                $detail = '';
            } else {
                $ok = false;
                $detail = (string)$r;
            }
        } catch (Throwable $e) {
            $ok = false;
            $detail = 'Excepción: ' . $e->getMessage();
        }
        $this->record($name, $ok ? self::STATUS_PASS : self::STATUS_FAIL, $detail, microtime(true) - $t0);
        return $ok;
    }

    public function assertTrue(bool $cond, string $name, string $detail = ''): bool
    {
        $this->record($name, $cond ? self::STATUS_PASS : self::STATUS_FAIL, $detail);
        return $cond;
    }

    public function assertEquals($expected, $actual, string $name): bool
    {
        $ok = $expected === $actual;
        $detail = $ok ? '' : 'esperado ' . $this->scalarToString($expected) . ', obtenido ' . $this->scalarToString($actual);
        $this->record($name, $ok ? self::STATUS_PASS : self::STATUS_FAIL, $detail);
        return $ok;
    }

    public function assertGreaterThan($min, $actual, string $name): bool
    {
        $ok = $actual > $min;
        $detail = $ok ? '' : 'esperado > ' . $this->scalarToString($min) . ', obtenido ' . $this->scalarToString($actual);
        $this->record($name, $ok ? self::STATUS_PASS : self::STATUS_FAIL, $detail);
        return $ok;
    }

    public function skip(string $name, string $reason): void
    {
        $this->record($name, self::STATUS_SKIP, $reason);
    }

    private function record(string $name, string $status, string $detail, float $ms = 0.0): void
    {
        $this->results[] = [
            'suite'  => $this->suite,
            'group'  => $this->group,
            'name'   => $name,
            'status' => $status,
            'detail' => $detail,
            'ms'     => round($ms, 3),
        ];
    }

    private function scalarToString($v): string
    {
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if ($v === null) {
            return 'null';
        }
        return (string)$v;
    }

    /** Consulta que devuelve todas las filas. */
    public function rows(string $sql, array $params = []): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Consulta que devuelve la primera fila o null. */
    public function one(string $sql, array $params = []): ?array
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** Consulta que devuelve un valor escalar. */
    public function scalar(string $sql, array $params = [])
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    public function elapsed(): float
    {
        return microtime(true) - $this->startedAt;
    }

    public function counts(): array
    {
        $c = [self::STATUS_PASS => 0, self::STATUS_FAIL => 0, self::STATUS_SKIP => 0];
        foreach ($this->results as $r) {
            $c[$r['status']] = ($c[$r['status']] ?? 0) + 1;
        }
        $c['total'] = count($this->results);
        return $c;
    }
}
