<?php
/**
 * Repositorio en memoria (pruebas) y en archivo JSON (demos sin SQL Server).
 *
 * - RepositorioCrmMemoria: todo en arreglos de PHP; lo usan las pruebas de
 *   probar-menu.php.
 * - RepositorioCrmArchivo (CRM_BD_TIPO=archivo): lo mismo, pero guarda en
 *   data/crm_demo.json con bloqueo de archivo. Sirve para ver el panel
 *   funcionando antes de crear las tablas. NO es para producción.
 *
 * Compatible con PHP 7.4+.
 */

require_once __DIR__ . '/bd.php';

class RepositorioCrmMemoria implements RepositorioCrm
{
    /** @var array{conversaciones: array<int, array<string, mixed>>, mensajes: list<array<string, mixed>>, sig_conv: int, sig_msg: int} */
    protected $datos = ['conversaciones' => [], 'mensajes' => [], 'sig_conv' => 1, 'sig_msg' => 1];

    /** Si se pone en true, todas las operaciones lanzan error (simula BD caída). */
    public $fallar = false;

    /**
     * Punto único para que la subclase de archivo cargue/guarde.
     *
     * @return mixed
     */
    protected function operar(callable $f, bool $escribe)
    {
        if ($this->fallar) {
            throw new RuntimeException('BD simulada caída');
        }
        return $f();
    }

    public function obtenerConversacion(int $id): ?array
    {
        return $this->operar(function () use ($id) {
            return $this->datos['conversaciones'][$id] ?? null;
        }, false);
    }

    public function obtenerConversacionAbierta(string $waId): ?array
    {
        return $this->operar(function () use ($waId) {
            foreach ($this->datos['conversaciones'] as $c) {
                if ($c['wa_id'] === $waId && $c['estado'] !== CRM_ESTADO_CERRADA) {
                    return $c;
                }
            }
            return null;
        }, false);
    }

    public function crearConversacion(string $waId, string $nombre, string $ahora): int
    {
        return $this->operar(function () use ($waId, $nombre, $ahora) {
            foreach ($this->datos['conversaciones'] as $c) {
                if ($c['wa_id'] === $waId && $c['estado'] !== CRM_ESTADO_CERRADA) {
                    return (int) $c['id'];
                }
            }
            $id = $this->datos['sig_conv']++;
            $this->datos['conversaciones'][$id] = [
                'id' => $id, 'wa_id' => $waId, 'nombre' => $nombre !== '' ? $nombre : null,
                'estado' => CRM_ESTADO_PENDIENTE, 'asesor_id' => null, 'asesor_nombre' => null,
                'creada' => $ahora, 'actualizada' => $ahora, 'tomada_en' => null, 'cerrada_en' => null,
                'cerrada_por' => null, 'ultimo_mensaje' => null, 'ultimo_mensaje_fecha' => null,
                'ultimo_entrante_fecha' => null,
            ];
            return $id;
        }, true);
    }

    public function listarConversaciones(?string $estado, int $limite): array
    {
        return $this->operar(function () use ($estado, $limite) {
            $filas = [];
            foreach ($this->datos['conversaciones'] as $c) {
                if ($estado === 'abiertas' && $c['estado'] === CRM_ESTADO_CERRADA) {
                    continue;
                }
                if ($estado !== null && $estado !== '' && $estado !== 'abiertas' && $c['estado'] !== $estado) {
                    continue;
                }
                $filas[] = $c;
            }
            usort($filas, function ($a, $b) {
                $cmp = strcmp((string) $b['actualizada'], (string) $a['actualizada']);
                return $cmp !== 0 ? $cmp : ($b['id'] <=> $a['id']);
            });
            return array_slice($filas, 0, max(1, min(500, $limite)));
        }, false);
    }

    public function tomarConversacion(int $id, string $asesorId, string $asesorNombre, string $ahora): array
    {
        return $this->operar(function () use ($id, $asesorId, $asesorNombre, $ahora) {
            $c = $this->datos['conversaciones'][$id] ?? null;
            if ($c === null) {
                return ['ok' => false, 'motivo' => 'no_existe'];
            }
            if ($c['estado'] === CRM_ESTADO_CERRADA) {
                return ['ok' => false, 'motivo' => 'cerrada'];
            }
            if ($c['estado'] === CRM_ESTADO_EN_ATENCION && (string) $c['asesor_id'] !== $asesorId) {
                return ['ok' => false, 'motivo' => 'tomada_por_otro'];
            }
            $c['estado'] = CRM_ESTADO_EN_ATENCION;
            $c['asesor_id'] = $asesorId;
            $c['asesor_nombre'] = $asesorNombre !== '' ? $asesorNombre : null;
            $c['tomada_en'] = $c['tomada_en'] ?? $ahora;
            $c['actualizada'] = $ahora;
            $this->datos['conversaciones'][$id] = $c;
            return ['ok' => true];
        }, true);
    }

    public function cerrarConversacion(int $id, string $cerradaPor, string $ahora): bool
    {
        return $this->operar(function () use ($id, $cerradaPor, $ahora) {
            $c = $this->datos['conversaciones'][$id] ?? null;
            if ($c === null || $c['estado'] === CRM_ESTADO_CERRADA) {
                return false;
            }
            $c['estado'] = CRM_ESTADO_CERRADA;
            $c['cerrada_en'] = $ahora;
            $c['cerrada_por'] = $cerradaPor;
            $c['actualizada'] = $ahora;
            $this->datos['conversaciones'][$id] = $c;
            return true;
        }, true);
    }

    public function agregarMensaje(int $conversacionId, array $mensaje): int
    {
        return $this->operar(function () use ($conversacionId, $mensaje) {
            $wamid = isset($mensaje['wamid']) && $mensaje['wamid'] !== '' ? (string) $mensaje['wamid'] : null;
            if ($wamid !== null) {
                foreach ($this->datos['mensajes'] as $m) {
                    if ($m['wamid'] === $wamid) {
                        return (int) $m['id'];
                    }
                }
            }
            if (!isset($this->datos['conversaciones'][$conversacionId])) {
                throw new RuntimeException('Conversación inexistente');
            }
            $id = $this->datos['sig_msg']++;
            $this->datos['mensajes'][] = [
                'id' => $id, 'conversacion_id' => $conversacionId,
                'direccion' => $mensaje['direccion'], 'autor' => $mensaje['autor'],
                'texto' => (string) $mensaje['texto'], 'tipo' => $mensaje['tipo'] ?? 'text',
                'wamid' => $wamid, 'estado_entrega' => $mensaje['estado_entrega'] ?? null,
                'error_entrega' => null, 'asesor_id' => $mensaje['asesor_id'] ?? null,
                'fecha' => (string) $mensaje['fecha'],
            ];
            $c = &$this->datos['conversaciones'][$conversacionId];
            $c['ultimo_mensaje'] = crmVistaPrevia((string) $mensaje['texto']);
            $c['ultimo_mensaje_fecha'] = (string) $mensaje['fecha'];
            $c['actualizada'] = (string) $mensaje['fecha'];
            if ($mensaje['direccion'] === 'entrante') {
                $c['ultimo_entrante_fecha'] = (string) $mensaje['fecha'];
            }
            unset($c);
            return $id;
        }, true);
    }

    public function listarMensajes(int $conversacionId, int $desdeId, int $limite): array
    {
        return $this->operar(function () use ($conversacionId, $desdeId, $limite) {
            $filas = [];
            foreach ($this->datos['mensajes'] as $m) {
                if ($m['conversacion_id'] === $conversacionId && $m['id'] > $desdeId) {
                    $filas[] = $m;
                }
            }
            return array_slice($filas, 0, max(1, min(500, $limite)));
        }, false);
    }

    public function obtenerMensajePorWamid(string $wamid): ?array
    {
        return $this->operar(function () use ($wamid) {
            foreach ($this->datos['mensajes'] as $m) {
                if ($m['wamid'] === $wamid) {
                    return $m;
                }
            }
            return null;
        }, false);
    }

    public function actualizarEstadoEntrega(string $wamid, string $estado, ?string $error): bool
    {
        return $this->operar(function () use ($wamid, $estado, $error) {
            foreach ($this->datos['mensajes'] as $i => $m) {
                if ($m['wamid'] !== $wamid) {
                    continue;
                }
                if ($m['direccion'] !== 'saliente' || !crmEstadoEntregaAplica($m['estado_entrega'], $estado)) {
                    return false;
                }
                $this->datos['mensajes'][$i]['estado_entrega'] = $estado;
                $this->datos['mensajes'][$i]['error_entrega'] = $error;
                return true;
            }
            return false;
        }, true);
    }
}

/**
 * Igual que el de memoria, pero persiste en un JSON (demo sin SQL Server).
 */
class RepositorioCrmArchivo extends RepositorioCrmMemoria
{
    /** @var string */
    private $archivo;

    public function __construct(string $archivo)
    {
        $this->archivo = $archivo;
        $dir = dirname($archivo);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
    }

    protected function operar(callable $f, bool $escribe)
    {
        if ($this->fallar) {
            throw new RuntimeException('BD simulada caída');
        }
        $fh = fopen($this->archivo, 'c+');
        if ($fh === false) {
            throw new RuntimeException('No se pudo abrir ' . basename($this->archivo));
        }
        if (function_exists('permisosCompartidos')) {
            permisosCompartidos($this->archivo);
        }
        try {
            flock($fh, $escribe ? LOCK_EX : LOCK_SH);
            $contenido = stream_get_contents($fh);
            $json = is_string($contenido) && $contenido !== '' ? json_decode($contenido, true) : null;
            $this->datos = is_array($json) && isset($json['conversaciones'])
                ? $json
                : ['conversaciones' => [], 'mensajes' => [], 'sig_conv' => 1, 'sig_msg' => 1];
            // JSON convierte las claves numéricas en cadenas: se restauran como enteros.
            $conv = [];
            foreach ($this->datos['conversaciones'] as $k => $c) {
                $conv[(int) $k] = $c;
            }
            $this->datos['conversaciones'] = $conv;

            $resultado = $f();

            if ($escribe) {
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, (string) json_encode($this->datos, JSON_UNESCAPED_UNICODE));
                fflush($fh);
            }
            return $resultado;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
