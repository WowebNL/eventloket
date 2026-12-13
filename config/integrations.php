<?php

return [

    /*
    | Retention window (in days) for the integration request log, which holds
    | one metadata row per outgoing call to an integration outside ZGW. The daily
    | integrations:prune-request-logs command deletes rows older than this. The
    | ZGW request log has its own window (zgw.request_log_retention_days).
    */
    'request_log_retention_days' => (int) env('INTEGRATION_LOG_RETENTION_DAYS', 14),

];
