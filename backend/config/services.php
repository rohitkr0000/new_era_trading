<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // On-chain deposit verification, direct against free public BNB Smart Chain RPC nodes (no API key needed —
    // Etherscan's free tier stopped covering BSC, so this calls eth_getTransactionReceipt straight on the chain
    // instead). Several nodes are tried in order so one being slow/rate-limited doesn't stop verification.
    'chain' => [
        'chain_id' => (int) env('CHAIN_ID', 56),
        'usdt'     => env('USDT_CONTRACT', '0x55d398326f99059fF775485246999027B3197955'),   // USDT (BEP20)
        'decimals' => (int) env('USDT_DECIMALS', 18),
        'rpc_urls' => array_values(array_filter(array_map('trim', explode(',', env(
            'CHAIN_RPC_URLS',
            'https://bsc-dataseed.binance.org/,https://bsc.publicnode.com,https://rpc.ankr.com/bsc,https://bsc-dataseed1.defibit.io/'
        ))))),
    ],

];
