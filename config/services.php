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

    // Lecture automatique des photos (Claude, vision) : suggestions de valeur sur les queries.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
    ],

    // Connexion par Microsoft 365 (Entra ID) : désactivée tant que l'identifiant, le secret et le tenant ne sont pas renseignés.
    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('MICROSOFT_REDIRECT_URI', '/auth/microsoft/callback'),
        // Tenant de l'organisation (ID ou domaine) : seuls ses comptes peuvent se connecter.
        'tenant' => env('MICROSOFT_TENANT_ID'),
    ],

    // Envoi des e-mails par Microsoft Graph (MAIL_MAILER=graph) : application Entra ID avec la permission Mail.Send.
    'ms_graph' => [
        'tenant_id' => env('MS_GRAPH_TENANT_ID'),
        'client_id' => env('MS_GRAPH_CLIENT_ID'),
        'client_secret' => env('MS_GRAPH_CLIENT_SECRET'),
        'sender' => env('MS_GRAPH_SENDER_EMAIL'),
        'sender_name' => env('MS_GRAPH_SENDER_NAME'),
        // Domaines des autres boîtes utilisables comme expéditeur (séparés par des virgules ; vide : celui de l'expéditeur).
        'sender_domains' => env('MS_GRAPH_SENDER_DOMAINS'),
    ],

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

];
