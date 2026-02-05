<?php

declare(strict_types=1);

return [
    'antenna' => [
        'host'     => env('AIS_ANTENNA_HOST', '127.0.0.1'),
        'port'     => env('AIS_ANTENNA_PORT', 5001),
        'protocol' => env('AIS_ANTENNA_PROTOCOL', 'TCP'),
    ],

    'receiver' => [
        'buffer_size'            => env('AIS_BUFFER_SIZE', 50),
        'buffer_timeout'         => env('AIS_BUFFER_TIMEOUT', 2),
        'reconnect_delay'        => env('AIS_RECONNECT_DELAY', 5),
        'max_reconnect_attempts' => env('AIS_MAX_RECONNECT', 10),
    ],

    'deduplication' => [
        'redis_prefix' => env('AIS_DEDUP_PREFIX', 'ais:dedup:'),
        'redis_ttl'    => env('AIS_DEDUP_TTL', 300),
        'bloom_filter' => [
            'key'        => env('AIS_BLOOM_KEY', 'ais:bloom:messages'),
            'capacity'   => env('AIS_BLOOM_CAPACITY', 5000000),
            'error_rate' => env('AIS_BLOOM_ERROR_RATE', 0.0001),
        ],
    ],

    'parser' => [
        'python_path'  => env('AIS_PYTHON_PATH', '/opt/venv/bin/python'),
        'script_path'  => env('AIS_PARSER_SCRIPT', base_path('python/ais_parser.py')),
        'worker_count' => env('AIS_PARSER_WORKERS', 2),
        'timeout'      => env('AIS_PARSER_TIMEOUT', 5),
    ],

    'analysis' => [
        'trigger_interval'   => env('AIS_ANALYSIS_INTERVAL', 180),
        'trigger_batch_size' => env('AIS_ANALYSIS_BATCH', 100),
        'queue'              => env('AIS_ANALYSIS_QUEUE', 'ais-analysis'),
    ],

    'minimax' => [
        'api_key'     => env('MINIMAX_API_KEY'),
        'group_id'    => env('MINIMAX_GROUP_ID'),
        'model'       => env('MINIMAX_MODEL', 'abab6.5-chat'),
        'base_url'    => env('MINIMAX_BASE_URL', 'https://api.minimax.chat/v1'),
        'timeout'     => env('MINIMAX_TIMEOUT', 30),
        'max_retries' => env('MINIMAX_MAX_RETRIES', 3),
    ],
];
