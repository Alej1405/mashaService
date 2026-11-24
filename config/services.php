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

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
    ],

    'python' => [
        'executable' => env('PYTHON_EXECUTABLE', 'python3'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Microservicio de declaraciones (SRI)
    |--------------------------------------------------------------------------
    | Vive en el VPS de microservicios. Sin URL configurada el ERP funciona
    | igual: solo no se puede generar el archivo.
    */

    'sri' => [
        'url'   => env('SRI_SERVICIO_URL'),
        'token' => env('SRI_SERVICIO_TOKEN'),
    ],

    // Normaliza unidades y calcula el costo de una receta. El ERP guarda; el
    // servicio procesa.
    'formulacion' => [
        'url'   => env('FORMULACION_SERVICIO_URL'),
        'token' => env('FORMULACION_SERVICIO_TOKEN'),
    ],

    // Costos y PVP (Java, laboratorio): costo por unidad y margen ↔ PVP al diseñar un producto.
    'costos' => [
        'url'   => env('COSTOS_SERVICIO_URL'),
        'token' => env('COSTOS_SERVICIO_TOKEN'),
    ],

    // Avisos del ERP hacia n8n. Default en código: no depende del .env del VPS.
    'n8n' => [
        'webhook_soporte' => env('N8N_WEBHOOK_SOPORTE', 'https://n8n.mashaec.net/webhook/masha-soporte'),
        'webhook_compras' => env('N8N_WEBHOOK_COMPRAS', 'https://n8n.mashaec.net/webhook/masha-compras'),
        // API pública de n8n: el ERP crea el flujo de cada buzón de facturas.
        'api_url'            => env('N8N_API_URL', 'https://n8n.mashaec.net/api/v1'),
        'api_key'            => env('N8N_API_KEY'),
        'credencial_secreto' => env('N8N_CREDENCIAL_SECRETO', '2P2Wn6zPHFQ10NpD'),
        // Adónde entrega n8n los XML: siempre el ERP público, también si se configura desde local.
        'erp_url'            => env('N8N_ERP_URL', 'https://erp.mashaec.net'),
    ],

];
