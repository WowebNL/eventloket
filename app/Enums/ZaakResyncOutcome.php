<?php

declare(strict_types=1);

namespace App\Enums;

enum ZaakResyncOutcome: string
{
    /** The zaak was read and the stored reference data already matched it. */
    case Unchanged = 'unchanged';

    /** The zaak was read and the stored reference data was brought in line with it. */
    case Updated = 'updated';

    /** Dry run: the zaak was read and the stored reference data differs; nothing was written. */
    case WouldUpdate = 'would_update';

    /** The zaak could not be read or written; nothing was changed. */
    case Failed = 'failed';
}
