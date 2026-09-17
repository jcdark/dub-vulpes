<?php

namespace App\Services;

use RuntimeException;

/**
 * O runner/sidecar respondeu 404 para a engine: ela não existe naquele
 * processo (runner velho ou id inexistente). Para UNLOAD isso é inocente —
 * engine que o runner não conhece nunca esteve residente.
 */
class EngineUnknownException extends RuntimeException {}
