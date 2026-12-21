<?php
declare(strict_types=1);

namespace WinCalend;

use RuntimeException;

/** Falha ao falar com o Google Calendar. A mensagem técnica vai só para o log. */
final class CalendarException extends RuntimeException
{
}
