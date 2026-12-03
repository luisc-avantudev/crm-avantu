<?php

/*
|--------------------------------------------------------------------------
| Regional settings
|--------------------------------------------------------------------------
|
| Values a tenant can pick for its currency (ISO 4217) and locale (BCP 47).
| Time zones accept any IANA identifier. The frontend shows the same lists
| as selectors in `frontend/src/lib/regional.ts`; a test keeps both in sync.
|
*/

return [

    'currencies' => [
        'COP', 'USD', 'EUR', 'MXN', 'PEN', 'CLP', 'ARS', 'BRL', 'UYU', 'PYG',
        'BOB', 'VES', 'CRC', 'GTQ', 'HNL', 'NIO', 'PAB', 'DOP', 'CAD', 'GBP',
    ],

    'locales' => [
        'es-CO', 'es-MX', 'es-PE', 'es-CL', 'es-AR', 'es-EC', 'es-VE', 'es-UY',
        'es-PY', 'es-BO', 'es-CR', 'es-PA', 'es-GT', 'es-HN', 'es-NI', 'es-SV',
        'es-DO', 'es-PR', 'es-US', 'es-ES', 'en-US', 'en-GB', 'pt-BR',
    ],

];
