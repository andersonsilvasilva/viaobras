<?php

return [
    /*
    | Validade máxima (em dias) de qualquer token de API. A expiração é obrigatória na emissão.
    */
    'api_token_max_days' => (int) env('API_TOKEN_MAX_DAYS', 90),

    /*
    | Validade padrão (em dias) de um convite por e-mail.
    */
    'invitation_ttl_days' => (int) env('INVITATION_TTL_DAYS', 7),

    /*
    | URL do frontend (links de e-mail: recuperação de senha e aceite de convite).
    */
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

    /*
    | Administradores da PLATAFORMA (D-P113): e-mails separados por vírgula, definidos só no .env do servidor.
    */
    'platform_admins' => array_values(array_filter(array_map(
        fn (string $email) => strtolower(trim($email)), explode(',', (string) env('PLATFORM_ADMIN_EMAILS', '')),
    ))),

    /*
    | Planos e limites (iguais à página de preços, viaobras-web/src/pricing/content.ts). NULL = informado na contratação.
    | Mudar aqui vale só para quem contratar depois: os limites ficam gravados na organização.
    */
    'plans' => [
        'start' => ['label' => 'Start', 'max_users' => 2, 'max_active_projects' => 2, 'advanced_dashboard' => false, 'ai_planning' => false, 'price' => ['monthly' => '149.00', 'annual' => '1490.00']],
        'pro' => ['label' => 'Pro', 'max_users' => 5, 'max_active_projects' => 5, 'price' => ['monthly' => '299.00', 'annual' => '2990.00']],
        'business' => ['label' => 'Business', 'max_users' => 15, 'max_active_projects' => 15, 'price' => ['monthly' => '599.00', 'annual' => '5990.00']],
        'enterprise' => ['label' => 'Enterprise', 'max_users' => null, 'max_active_projects' => null],
    ],

    /*
    | IA assistiva do planejamento (a partir do plano Pro; sem limite de gerações por plano). Os tetos abaixo existem só
    | para que um erro ou abuso não gere custo alto: valem por usuário e por organização.
    */
    /*
    | WhatsApp (Evolution API, instância do ViaObras). Sem as três variáveis, nada é enviado e a tela mostra "não ligado".
    */
    'whatsapp' => [
        'url' => env('EVOLUTION_API_URL'),
        'instance' => env('EVOLUTION_INSTANCE'),
        'token' => env('EVOLUTION_TOKEN'),
    ],

    /*
    | Ponte com o backup do servidor (Plataforma → Backup): pasta compartilhada onde o app deixa pedidos e lê a situação.
    */
    'backup' => [
        'bridge_path' => env('BACKUP_BRIDGE_PATH', storage_path('app/backup-bridge')),
        'min_interval_minutes' => 10,
        'stale_minutes' => 20,
    ],

    'ai' => [
        'model' => env('AI_MODEL', 'claude-sonnet-5-5'),
        'max_output_tokens' => 8000,
        'timeout_seconds' => 120,
        'description_max_chars' => 4000,
        'max_stages' => 30,
        'max_activities_per_stage' => 40,
        'max_activities' => 200,
        'per_user_per_hour' => 5,
        'per_organization_per_hour' => 15,
        'per_organization_per_day' => 60,
    ],

    /*
    | Cobrança das assinaturas (ASSINATURAS_DASHBOARD_MODELO.md). Preços iguais aos da página de planos; Enterprise tem
    | valor sob proposta. Implantação: cobrada uma vez no plano mensal e isenta no anual.
    | `issue_lead_days`: com quantos dias de antecedência a cobrança é emitida sozinha.
    */
    'billing' => [
        'setup_fee' => '1199.00',
        'issue_lead_days' => 10,
        'grace_days' => 10,
    ],

    /*
    | Documentos (D-P15): disco privado (local no desenvolvimento; S3 por configuração), sem URL pública.
    | O acesso é por URL assinada de curta duração. Limites conservadores até haver antivírus (FASE2_MODELO §6).
    */
    'documents' => [
        'disk' => env('DOCUMENTS_DISK', 'documents'),
        'max_kb' => (int) env('DOCUMENTS_MAX_KB', 20480),
        'signed_url_minutes' => (int) env('DOCUMENTS_SIGNED_URL_MINUTES', 5),
        'allowed_mimes' => [
            'application/pdf', 'image/png', 'image/jpeg', 'image/webp',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ],
    ],

    /*
    | Relatório do orçamento (4D): PDF e imagens pelo Chrome headless chamado pela linha de comando (sem Node e sem
    | biblioteca). CHROME_PATH vazio: procura o Chrome/Chromium/Edge nos caminhos usuais. CHROME_NO_SANDBOX=true só
    | em container (a imagem de produção já define os dois).
    */
    'reports' => [
        'chrome_path' => env('CHROME_PATH'),
        'chrome_no_sandbox' => (bool) env('CHROME_NO_SANDBOX', false),
        'timeout' => (int) env('REPORT_TIMEOUT', 60),
    ],
];
