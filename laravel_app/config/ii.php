<?php

return [
    // Single UI release label, no scattered stale VS6-style strings.
    'release' => env('II_PRODUCT_RELEASE', 'V11'),
    // Qualification of an existing reviewed local model only. Never download.
    'local_ai' => [
        'enabled' => env('II_LOCAL_AI_ENABLED', false),
        'offline_reviewed' => env('II_LOCAL_AI_OFFLINE_REVIEWED', false),
        'model' => env('II_LOCAL_AI_MODEL', ''),
        'digest' => env('II_LOCAL_AI_DIGEST', ''),
        'document_processing' => env('II_LOCAL_AI_DOCUMENT_PROCESSING', false),
        'document_review_sha256' => env('II_LOCAL_AI_DOCUMENT_REVIEW_SHA256', ''),
    ],
    // Global availability / kill switch. Owner opt-in is a new encrypted
    // Gemini credential plus exact per-request consent. No key = no inference.
    // Explicit false disables all requests, even for connected owners.
    'cloud_ai' => [
        'enabled' => env('II_CLOUD_AI_ENABLED', true),
        'document_review_sha256' => env('II_CLOUD_AI_DOCUMENT_REVIEW_SHA256', ''),
        'groq_document_review_sha256' => env('II_CLOUD_AI_GROQ_DOCUMENT_REVIEW_SHA256', ''),
    ],
    'official_connectors' => [
        'sec_companyfacts' => [
            'host' => 'data.sec.gov',
            'rate_limit_per_minute' => 2,
            'usage' => 'user-initiated internal research review',
            'redistribution' => false,
        ],
    ],
    // BYOK local: zero application-wide vendor credentials and no device sync.
    'connectivity_mode' => 'BYOK_LOCAL',
    'multi_device_sync' => false,
    'shared_market_data_key' => false,
    'marketdata' => [
        'provider' => 'marketdata',
        'byok' => true,
        'local_only' => true,
        'export_allowed' => false,
        'raw_archival_allowed' => false,
        'cloud_transfer_allowed' => false,
    ],
    'fred' => [
        'source_id' => 'FRED',
        'name' => 'Federal Reserve Economic Data',
        'endpoint' => env('II_FRED_CSV_ENDPOINT', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id={series}'),
        'terms_url' => 'https://fred.stlouisfed.org/docs/api/terms_of_use.html',
        'attribution' => 'This product uses FRED data but is not endorsed or certified by the Federal Reserve Bank of St. Louis.',
        // Empty by default: FRED access is not a data-redistribution license.
        // A per-series reviewed receipt with explicit use scope is required
        // before the CSV endpoint may return source-derived numbers.
        'report_rights' => [],
        'series' => [
            'CPIAUCSL' => [
                'title' => 'Consumer Price Index for All Urban Consumers',
                'units' => 'Index 1982-1984=100',
                'frequency' => 'Monthly',
                'owner' => 'U.S. Bureau of Labor Statistics',
            ],
            'FEDFUNDS' => [
                'title' => 'Federal Funds Effective Rate',
                'units' => 'Percent',
                'frequency' => 'Monthly',
                'owner' => 'Board of Governors of the Federal Reserve System',
            ],
        ],
    ],
];
