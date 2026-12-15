<?php

return [

    // An environment value always arrives as a string; Carbon's add* methods
    // reject a string, so cast it here once for every caller.
    'expiration_days' => (int) env('INVITES_EXPIRATION_DAYS', 14),

];
