<?php
declare(strict_types=1);

namespace WinCalend;

use RuntimeException;

/** Mover a escala: já existe escala do evento de destino na data de destino. */
final class TargetTakenException extends RuntimeException
{
    public function __construct(public readonly array $existing)
    {
        parent::__construct('Já existe escala desse evento nessa data.');
    }
}
