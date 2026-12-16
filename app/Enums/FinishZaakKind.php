<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The two ways a zaak is closed from Eventloket: a behandelaar finishes it, or
 * the organisator withdraws the aanvraag. Both run the same chain; they differ
 * in who is told what.
 */
enum FinishZaakKind: string
{
    case Finish = 'finish';
    case Withdraw = 'withdraw';

    /**
     * @param  array<string, string>  $replace
     */
    public function text(string $key, array $replace = []): string
    {
        return __("shared/finish-zaak.{$this->value}.{$key}", $replace);
    }
}
