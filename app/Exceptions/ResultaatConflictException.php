<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * The zaak already has a resultaat of another resultaattype than the one being
 * recorded. A zaaksysteem does not let a resultaat change its type, so trying
 * again cannot help: the job that meets this fails at once, and the zaak keeps
 * the resultaat it has.
 *
 * The message names the zaak by its local id and both resultaattypen by their
 * omschrijving (or url when that could not be read), nothing from the zaak
 * itself.
 */
class ResultaatConflictException extends RuntimeException
{
    public function __construct(
        public readonly int|string $zaakId,
        public readonly string $existing,
        public readonly string $requested,
    ) {
        parent::__construct(sprintf(
            'Zaak %s already has a resultaat of type "%s"; a resultaat of type "%s" was not recorded.',
            $zaakId,
            $existing,
            $requested,
        ));
    }
}
