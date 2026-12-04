<?php

return [

    /*
    | Outgoing webhooks and connector endpoints are refused when their host is
    | a private or reserved address (SSRF protection). Turn this on only in a
    | local environment to test against a receiver on the same network.
    */
    'allow_private_networks' => (bool) env('INTEGRATIONS_ALLOW_PRIVATE_NETWORKS', false),

];
