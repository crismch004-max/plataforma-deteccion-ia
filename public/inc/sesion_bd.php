<?php
// Sesiones guardadas en PostgreSQL: así nadie se sale cuando Render reinicia o apaga el servidor
// (los archivos de sesión del servidor se borran en cada reinicio). Solo guarda lo que ya iba en la sesión.
// Se llama a sesiones_en_bd() antes de cada session_start(). Si no hay base, se usan archivos como antes.
require_once __DIR__ . '/db.php';

const SES_HORAS = 12;   // una sesión sin uso durante este tiempo se borra

class SesionBD implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface {
    public function __construct(private PDO $pdo) {}

    /** Ejecuta la consulta; la primera vez crea la tabla. */
    private function consulta(string $sql, array $v): PDOStatement {
        try {
            $st = $this->pdo->prepare($sql); $st->execute($v);
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '42P01') throw $ex;
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS sesiones (id CHAR(64) PRIMARY KEY, datos TEXT NOT NULL, actualizado TIMESTAMPTZ NOT NULL DEFAULT now())');
            $st = $this->pdo->prepare($sql); $st->execute($v);
        }
        return $st;
    }
    // En la base solo se guarda la huella del identificador, no el valor de la cookie.
    private function clave(string $id): string { return hash('sha256', $id); }
    private function datos(string $id): ?string {
        $d = $this->consulta('SELECT datos FROM sesiones WHERE id = ? AND actualizado > now() - interval \'' . SES_HORAS . ' hours\'', [$this->clave($id)])->fetchColumn();
        return $d === false ? null : (string) base64_decode($d);
    }
    private function intentar(callable $f): bool {
        try { $f(); } catch (Throwable $ex) { error_log('sesión en la base: ' . $ex->getMessage()); }
        return true;
    }

    public function open(string $ruta, string $nombre): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false {
        try { return $this->datos($id) ?? ''; }
        catch (Throwable $ex) { error_log('sesión en la base: ' . $ex->getMessage()); return ''; }
    }
    public function write(string $id, string $datos): bool {
        return $this->intentar(fn() => $this->consulta('INSERT INTO sesiones (id, datos) VALUES (?, ?) ON CONFLICT (id) DO UPDATE SET datos = EXCLUDED.datos, actualizado = now()',
                                                       [$this->clave($id), base64_encode($datos)]));
    }
    public function validateId(string $id): bool {
        try { return $this->datos($id) !== null; } catch (Throwable $ex) { return true; }
    }
    public function updateTimestamp(string $id, string $datos): bool { return $this->write($id, $datos); }
    public function destroy(string $id): bool {
        return $this->intentar(fn() => $this->consulta('DELETE FROM sesiones WHERE id = ?', [$this->clave($id)]));
    }
    public function gc(int $max): int|false {
        $this->intentar(fn() => $this->consulta('DELETE FROM sesiones WHERE actualizado < now() - interval \'' . SES_HORAS . ' hours\'', []));
        return 0;
    }
}

function sesiones_en_bd(): void {
    static $hecho = false;
    if ($hecho || session_status() === PHP_SESSION_ACTIVE) return;
    $hecho = true;
    try { session_set_save_handler(new SesionBD(db()), true); }
    catch (Throwable $ex) { error_log('sesión en la base: ' . $ex->getMessage()); }
}
