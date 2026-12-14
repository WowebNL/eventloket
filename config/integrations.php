<?php

return [

    /*
    | Retention window (in days) for the integration request log, which holds
    | one metadata row per outgoing call to an integration outside ZGW. The daily
    | integrations:prune-request-logs command deletes rows older than this. The
    | ZGW request log has its own window (zgw.request_log_retention_days).
    */
    'request_log_retention_days' => (int) env('INTEGRATION_LOG_RETENTION_DAYS', 14),

    /*
    | Failure share (in percent of the requests in the last 24 hours) from which
    | an integration is shown as partly failing on the Koppelingen pages. A
    | failure is a connection failure, a 5xx, or a 401, 403 or 429; other 4xx
    | answers do not count. A single connection failure also marks it.
    */
    'status_degraded_percentage' => (float) env('INTEGRATION_STATUS_DEGRADED_PERCENTAGE', 5),

];
