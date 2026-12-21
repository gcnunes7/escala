<?php
declare(strict_types=1);

namespace WinCalend;

use RuntimeException;

/** Evento do Win.Calend com bloco [ESCALA_DATA] ilegível: somente leitura. */
final class BrokenEventException extends RuntimeException
{
}
