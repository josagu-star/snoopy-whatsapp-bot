<?php
/**
 * Validador de un subconjunto de JSON Schema, el que usan las herramientas:
 * object, string, integer, boolean, array, enum, pattern, min/max,
 * required, additionalProperties y default.
 *
 * No es un validador genérico. Cubre lo que este servidor publica en
 * inputSchema y devuelve un mensaje en español que el modelo puede corregir.
 */

declare(strict_types=1);

/**
 * @param array<string, mixed> $esquema
 * @param mixed $valor
 * @return array{0: mixed, 1: ?string} valor normalizado y error, o null si vale
 */
function mcpValidarEsquema(array $esquema, $valor, string $ruta = ''): array
{
    $tipo = (string) ($esquema['type'] ?? '');
    $donde = $ruta === '' ? 'la entrada' : $ruta;

    if ($tipo === 'object') {
        // json_decode('{}') y json_decode('[]') producen ambos [].
        // Un objeto vacío es válido; una lista con elementos no lo es.
        if (!is_array($valor) || (array_is_list($valor) && $valor !== [])) {
            return [null, ucfirst($donde) . ' debe ser un objeto JSON.'];
        }
        return mcpValidarObjeto($esquema, $valor, $ruta);
    }

    if ($tipo === 'string') {
        if (!is_string($valor)) {
            return [null, ucfirst($donde) . ' debe ser texto.'];
        }
        $min = (int) ($esquema['minLength'] ?? 0);
        $max = isset($esquema['maxLength']) ? (int) $esquema['maxLength'] : null;
        $largo = function_exists('mb_strlen') ? mb_strlen($valor, 'UTF-8') : strlen($valor);
        if ($largo < $min) {
            return [null, ucfirst($donde) . " debe tener al menos $min caracteres."];
        }
        if ($max !== null && $largo > $max) {
            return [null, ucfirst($donde) . " no puede pasar de $max caracteres (tiene $largo)."];
        }
        if (isset($esquema['enum']) && is_array($esquema['enum']) && !in_array($valor, $esquema['enum'], true)) {
            $opciones = implode(', ', array_map('strval', $esquema['enum']));
            return [null, ucfirst($donde) . " debe ser uno de: $opciones."];
        }
        if (isset($esquema['pattern'])) {
            $patron = '#' . str_replace('#', '\#', (string) $esquema['pattern']) . '#u';
            if (preg_match($patron, $valor) !== 1) {
                $mensaje = (string) ($esquema['x-formato'] ?? (ucfirst($donde) . ' no tiene el formato esperado.'));
                return [null, $mensaje];
            }
        }
        return [$valor, null];
    }

    if ($tipo === 'integer') {
        if (is_string($valor) && preg_match('/^-?[0-9]+$/', $valor) === 1) {
            $valor = (int) $valor;
        }
        if (!is_int($valor)) {
            return [null, ucfirst($donde) . ' debe ser un número entero.'];
        }
        if (isset($esquema['minimum']) && $valor < (int) $esquema['minimum']) {
            return [null, ucfirst($donde) . ' debe ser como mínimo ' . (int) $esquema['minimum'] . '.'];
        }
        if (isset($esquema['maximum']) && $valor > (int) $esquema['maximum']) {
            return [null, ucfirst($donde) . ' debe ser como máximo ' . (int) $esquema['maximum'] . '.'];
        }
        return [$valor, null];
    }

    if ($tipo === 'boolean') {
        if (!is_bool($valor)) {
            return [null, ucfirst($donde) . ' debe ser true o false.'];
        }
        return [$valor, null];
    }

    if ($tipo === 'array') {
        if (!is_array($valor) || !array_is_list($valor)) {
            return [null, ucfirst($donde) . ' debe ser una lista JSON.'];
        }
        $maxItems = isset($esquema['maxItems']) ? (int) $esquema['maxItems'] : null;
        if ($maxItems !== null && count($valor) > $maxItems) {
            return [null, ucfirst($donde) . " admite como máximo $maxItems elementos."];
        }
        $items = isset($esquema['items']) && is_array($esquema['items']) ? $esquema['items'] : null;
        $salida = [];
        foreach ($valor as $i => $item) {
            if ($items === null) {
                $salida[] = $item;
                continue;
            }
            [$normal, $error] = mcpValidarEsquema($items, $item, $donde . '[' . $i . ']');
            if ($error !== null) {
                return [null, $error];
            }
            $salida[] = $normal;
        }
        return [$salida, null];
    }

    return [null, 'Esquema interno no soportado en ' . $donde . '.'];
}

/**
 * @param array<string, mixed> $esquema
 * @param array<mixed> $valor
 * @return array{0: mixed, 1: ?string}
 */
function mcpValidarObjeto(array $esquema, array $valor, string $ruta): array
{
    $props = isset($esquema['properties']) && is_array($esquema['properties']) ? $esquema['properties'] : [];
    $adicionales = $esquema['additionalProperties'] ?? true;
    $salida = [];

    foreach ($props as $nombre => $sub) {
        if (!is_string($nombre) || !is_array($sub)) {
            continue;
        }
        if (!array_key_exists($nombre, $valor)) {
            if (array_key_exists('default', $sub)) {
                $salida[$nombre] = $sub['default'];
            }
            continue;
        }
        $camino = $ruta === '' ? $nombre : $ruta . '.' . $nombre;
        [$normal, $error] = mcpValidarEsquema($sub, $valor[$nombre], $camino);
        if ($error !== null) {
            return [null, $error];
        }
        $salida[$nombre] = $normal;
    }

    foreach ($valor as $nombre => $item) {
        $clave = (string) $nombre;
        if (isset($props[$clave])) {
            continue;
        }
        if ($adicionales === false) {
            $permitidas = implode(', ', array_keys($props));
            return [null, "El campo \"$clave\" no es válido. Campos permitidos: $permitidas."];
        }
        if (is_array($adicionales)) {
            $camino = ($ruta === '' ? '' : $ruta . '.') . $clave;
            [$normal, $error] = mcpValidarEsquema($adicionales, $item, $camino);
            if ($error !== null) {
                return [null, $error];
            }
            $salida[$clave] = $normal;
            continue;
        }
        $salida[$clave] = $item;
    }

    foreach ((array) ($esquema['required'] ?? []) as $req) {
        $req = (string) $req;
        if (!array_key_exists($req, $salida)) {
            return [null, "Falta el campo obligatorio \"$req\"."];
        }
    }

    return [$salida, null];
}

/**
 * Quita las claves x-* (mensajes de ayuda internos) antes de publicar
 * el esquema al cliente. JSON Schema ignora las claves desconocidas,
 * pero no hace falta enviarlas.
 *
 * @param array<string, mixed> $esquema
 * @return array<string, mixed>
 */
function mcpEsquemaPublico(array $esquema): array
{
    $limpio = [];
    foreach ($esquema as $clave => $valor) {
        if (!is_string($clave) || str_starts_with($clave, 'x-')) {
            continue;
        }
        if ($clave === 'properties' && is_array($valor)) {
            $props = [];
            foreach ($valor as $nombre => $sub) {
                $props[$nombre] = is_array($sub) ? mcpEsquemaPublico($sub) : $sub;
            }
            $limpio[$clave] = $props;
            continue;
        }
        if (($clave === 'items' || $clave === 'additionalProperties') && is_array($valor)) {
            $limpio[$clave] = mcpEsquemaPublico($valor);
            continue;
        }
        $limpio[$clave] = $valor;
    }
    return $limpio;
}
