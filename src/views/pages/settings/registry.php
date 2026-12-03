<?php

require_once __DIR__ . '/../../../utils/workforce_availability.php';

/**
 * Settings information architecture.
 *
 * Keep route and permission metadata here so the dashboard, sidebar, and tests
 * all use the same source of truth. `tab` values intentionally remain the
 * legacy values consumed by settings_handler.php and dedicated tab handlers.
 */
function pa_settings_registry(): array
{
    $registry = [
        'account' => [
            'title' => 'My Account & Security',
            'short_title' => 'Account & Security',
            'marker' => 'AS',
            'description' => 'Manage your profile, password, sign-in methods, and trusted devices.',
            'keywords' => 'profile password security two factor 2fa totp passkey trusted devices sessions',
            'items' => [
                'profile' => [
                    'title' => 'Profile & password',
                    'description' => 'Update your password and review your account details.',
                    'href' => '/?page=account',
                    'keywords' => 'profile account password email',
                ],
                'security' => [
                    'title' => 'Sign-in security',
                    'description' => 'Manage authenticator verification, passkeys, and trusted devices.',
                    'href' => '/?page=account#security',
                    'keywords' => 'totp authenticator two factor 2fa passkey trusted devices',
                ],
            ],
        ],
        'business' => [
            'title' => 'Business Profile & Branding',
            'short_title' => 'Business & Branding',
            'marker' => 'BP',
            'description' => 'Business identity, branding, public access, integrations, and installation defaults.',
            'keywords' => 'business brand logo domain address timezone google email smtp integration installation',
            'items' => [
                'system' => [
                    'title' => 'Business & installation',
                    'description' => 'Business details, logo, domain, email providers, maps, and installation defaults.',
                    'tab' => 'system',
                    'permission' => 'settings.manage',
                    'roles' => ['admin', 'owner'],
                    'keywords' => 'system brand logo domain business email smtp gmail google maps routes timezone',
                    'form_mode' => 'wrapped',
                ],
            ],
        ],
        'people' => [
            'title' => 'People & Access',
            'short_title' => 'People & Access',
            'marker' => 'PA',
            'description' => 'Accounts, roles, permissions, and access boundaries.',
            'keywords' => 'people users accounts roles permissions access',
            'items' => [
                'business-units' => [
                    'title' => 'Worker profiles & access',
                    'description' => 'Manage worker relationships, documents, capabilities, accounts, and permissions.',
                    'tab' => 'business-units',
                    'permission' => 'settings.manage',
                    'keywords' => 'workers employees contractors documents scopes access',
                    'form_mode' => 'self',
                ],
                'accounts' => [
                    'title' => 'User accounts',
                    'description' => 'Create accounts and manage each person’s access.',
                    'href' => '/?page=accounts',
                    'permission' => 'users.view',
                    'roles' => ['admin'],
                    'keywords' => 'users accounts employees contractors access',
                ],
                'permissions' => [
                    'title' => 'Roles & permissions',
                    'description' => 'Define role permissions for this installation.',
                    'tab' => 'permissions',
                    'permission' => 'settings.manage',
                    'roles' => ['admin'],
                    'keywords' => 'roles permissions acl capabilities',
                    'form_mode' => 'self',
                ],
            ],
        ],
        'work' => [
            'title' => 'Work, Jobs & Pay',
            'short_title' => 'Work, Jobs & Pay',
            'marker' => 'WJ',
            'description' => 'Time access, mileage, Job locations, workflow, and compensation defaults.',
            'keywords' => 'work jobs pay time review mileage locations scheduling compensation workflow',
            'items' => [
                'work-types' => [
                    'title' => 'Work Activities',
                    'description' => 'Define reusable activities workers select when recording time.',
                    'tab' => 'work-types',
                    'permission' => 'workforce.catalog.manage',
                    'keywords' => 'work types client billing hourly fixed base overage percentage pay compensation',
                    'form_mode' => 'self',
                ],
                'assignments' => [
                    'title' => 'Assignments & compensation review',
                    'description' => 'Offer planned Job work and approve eligible worker compensation.',
                    'tab' => 'assignments',
                    'permission' => 'settings.manage',
                    'keywords' => 'assignments offer accept decline compensation approve payable',
                    'form_mode' => 'self',
                ],
                'pay-periods' => [
                    'title' => 'Pay periods & statements',
                    'description' => 'Choose the review cadence and close employee or contractor statements.',
                    'tab' => 'pay-periods',
                    'permission' => 'settings.manage',
                    'keywords' => 'weekly biweekly semimonthly monthly pay period statements settlement',
                    'form_mode' => 'self',
                ],
                'workflow' => [
                    'title' => 'Workflow defaults',
                    'description' => 'Configure time and workforce defaults, document conversion, mileage, and Job location behavior.',
                    'tab' => 'workflow',
                    'permission' => 'settings.manage',
                    'keywords' => 'workflow workforce pay billing currency quote conversion time approval mileage route job project location',
                    'form_mode' => 'wrapped',
                ],
            ],
        ],
        'sales' => [
            'title' => 'Sales, Catalog & Documents',
            'short_title' => 'Sales & Documents',
            'marker' => 'SD',
            'description' => 'Catalog entries, document behavior, presentation, and standard terms.',
            'keywords' => 'sales service library services packages documents quotes contracts invoices terms',
            'items' => [
                'item-library' => [
                    'title' => 'Service Library',
                    'description' => 'Manage client services, packages, and their linked Work Activities.',
                    'tab' => 'item-library',
                    'permission' => 'settings.manage',
                    'keywords' => 'service library services fees packages work activities worker compensation',
                    'form_mode' => 'self',
                ],
                'documents' => [
                    'title' => 'Document settings',
                    'description' => 'Quote, contract, invoice, and document customization options.',
                    'tab' => 'documents',
                    'permission' => 'settings.manage',
                    'keywords' => 'quotes contracts invoices customization custom fields document display',
                    'form_mode' => 'self',
                ],
                'terms' => [
                    'title' => 'Terms & validity',
                    'description' => 'Set standard terms and public document validity.',
                    'tab' => 'terms',
                    'permission' => 'settings.manage',
                    'keywords' => 'terms conditions validity long term on demand',
                    'form_mode' => 'wrapped',
                ],
            ],
        ],
        'billing' => [
            'title' => 'Billing & Taxes',
            'short_title' => 'Billing & Taxes',
            'marker' => 'BT',
            'description' => 'Payment defaults, processing behavior, tax rates, and tax imports.',
            'keywords' => 'billing payment stripe surcharge taxes rates import',
            'items' => [
                'billing' => [
                    'title' => 'Billing & payments',
                    'description' => 'Configure payment methods, invoice defaults, and payment processing.',
                    'tab' => 'billing',
                    'permission' => 'settings.manage',
                    'keywords' => 'billing payment methods net terms stripe surcharge processor',
                    'form_mode' => 'wrapped',
                ],
                'taxes' => [
                    'title' => 'Taxes',
                    'description' => 'Manage tax rates, lookup behavior, and tax data imports.',
                    'tab' => 'taxes',
                    'permission' => 'settings.manage',
                    'keywords' => 'tax rates state county lookup csv import',
                    'form_mode' => 'self',
                ],
                'pricing-adjustments' => [
                    'title' => 'Pricing adjustments',
                    'description' => 'Manage reusable percentage adjustments for projects, contracts, and their documents.',
                    'tab' => 'pricing-adjustments',
                    'permission' => 'financial.manage',
                    'keywords' => 'pricing adjustment discount reusable customer project contract percentage',
                    'form_mode' => 'self',
                ],
            ],
        ],
        'communications' => [
            'title' => 'Communications & Integrations',
            'short_title' => 'Communications',
            'marker' => 'CI',
            'description' => 'Automated notices, reminders, client links, and storage connections.',
            'keywords' => 'communications notifications reminders email automation integrations links storage dropbox drive s3',
            'items' => [
                'notifications' => [
                    'title' => 'Notifications & automation',
                    'description' => 'Control reminders, receipts, system tasks, and administrative emails.',
                    'tab' => 'notifications',
                    'permission' => 'settings.manage',
                    'keywords' => 'notifications automation reminders receipts cron email onboarding',
                    'form_mode' => 'wrapped',
                ],
                'links' => [
                    'title' => 'Links & storage',
                    'description' => 'Configure external storage providers and link resolution.',
                    'tab' => 'links',
                    'permission' => 'settings.manage',
                    'keywords' => 'links storage dropbox google drive s3 resolver',
                    'form_mode' => 'self',
                ],
            ],
        ],
        'data' => [
            'title' => 'Data, Backups & System',
            'short_title' => 'Data & System',
            'marker' => 'DS',
            'description' => 'Backups, logs, diagnostics, and API access.',
            'keywords' => 'data backups restore logs diagnostics api keys system',
            'items' => [
                'backup' => [
                    'title' => 'Backups & restore',
                    'description' => 'Configure, create, download, and restore backups.',
                    'tab' => 'backup',
                    'permission' => 'settings.manage',
                    'keywords' => 'backup restore retention download database files',
                    'form_mode' => 'self',
                ],
                'logs' => [
                    'title' => 'Logs & diagnostics',
                    'description' => 'Review application activity and diagnostic logs.',
                    'tab' => 'logs',
                    'permission' => 'settings.manage',
                    'keywords' => 'logs audit diagnostics errors requests',
                    'form_mode' => 'self',
                ],
                'api-keys' => [
                    'title' => 'API keys',
                    'description' => 'Manage credentials used by approved integrations.',
                    'href' => '/?page=api-keys',
                    'permission' => 'api_keys.view',
                    'keywords' => 'api keys integrations credentials',
                ],
                'directory-management' => [
                    'title' => 'Directory management',
                    'description' => 'Optionally make client and organization topology read-only when a fully authorized external application is healthy.',
                    'tab' => 'directory-management',
                    'permission' => 'settings.manage',
                    'roles' => ['admin', 'owner'],
                    'keywords' => 'directory external application clients organizations read only policy',
                    'form_mode' => 'self',
                ],
            ],
        ],
    ];

    $registry['communications']['items']['external-ops'] = [
        'title' => 'Custom integrations',
        'description' => 'Configure optional deployment-specific application synchronization.',
        'tab' => 'external-ops',
        'permission' => 'settings.manage',
        'roles' => ['admin', 'owner'],
        'keywords' => 'advanced custom external operations application entitlements webhook synchronization',
        'form_mode' => 'self',
    ];

    // Eight destinations. Every legacy tab keeps its name, form and save handler;
    // only its place in the rail changes. Sections that live inside another tab's
    // form are listed where people look for them, as links to that tab.
    $items = array_merge(...array_map(static fn (array $category): array => $category['items'], array_values($registry)));
    $group = static function (string $title, string $marker, string $description, string $keywords, array $keys) use (&$items): array {
        $picked = [];
        foreach ($keys as $key) {
            if (isset($items[$key])) $picked[$key] = $items[$key];
        }
        return [
            'title' => $title,
            'short_title' => $title,
            'marker' => $marker,
            'description' => $description,
            'keywords' => $keywords,
            'items' => $picked,
        ];
    };
    $items['quote-conversion'] = [
        'title' => 'Quote conversion',
        'description' => 'What an approved quote becomes.',
        'href' => '/?page=settings&tab=workflow#quote-conversion',
        'permission' => 'settings.manage',
        'keywords' => 'quote conversion approve contract invoice',
    ];
    $items['recurring-billing'] = [
        'title' => 'Recurring billing',
        'description' => 'Recurring invoice generation and contract auto-termination.',
        'href' => '/?page=settings&tab=notifications#recurring-billing',
        'permission' => 'settings.manage',
        'keywords' => 'recurring invoice generation cron schedule auto termination long term contracts',
    ];
    $items['system']['title'] = 'Business, brand & email';

    $registry = [
        'account' => $group('Account', 'AS', 'Your profile and sign-in security.', $registry['account']['keywords'], ['profile', 'security']),
        'team' => $group('Team & access', 'TA', 'Users, roles and worker profiles.', $registry['people']['keywords'], ['accounts', 'permissions', 'business-units']),
        'business' => $group('Business', 'BP', 'Business details, brand, domain, timezone, routes and outgoing email.', $registry['business']['keywords'], ['system']),
        'documents' => $group('Documents', 'DO', 'Quotes, contracts, invoices, terms and quote conversion.', 'documents quotes contracts invoices numbering validity signature custom fields terms conditions conversion', ['documents', 'terms', 'quote-conversion']),
        'billing' => $group('Billing', 'BI', 'Payments, Stripe, surcharges and recurring billing.', 'billing payments autopay stripe surcharge processor imports recurring invoices', ['billing', 'recurring-billing']),
        'pricing' => $group('Taxes & pricing', 'TP', 'Taxes, pricing adjustments and the Service Library.', 'taxes rates pricing adjustments discounts service library catalog packages', ['taxes', 'pricing-adjustments', 'item-library']),
        'workforce' => $group('Workforce', 'WF', $registry['work']['description'], $registry['work']['keywords'], ['work-types', 'assignments', 'pay-periods', 'workflow']),
        'system' => $group('System', 'SI', 'Notifications, storage, integrations, API keys, backups and logs.', $registry['communications']['keywords'] . ' ' . $registry['data']['keywords'], ['notifications', 'links', 'external-ops', 'api-keys', 'directory-management', 'backup', 'logs']),
    ];

    if (!pa_workforce_enabled()) {
        foreach ($registry as &$category) {
            foreach (pa_workforce_settings_tabs() as $shelvedTab) {
                unset($category['items'][$shelvedTab]);
            }
        }
        unset($category);
        $registry['workforce']['title'] = 'Workflow';
        $registry['workforce']['short_title'] = 'Workflow';
        $registry['workforce']['description'] = 'Document conversion, mileage and location defaults.';
        $registry['workforce']['items']['workflow']['description'] = 'Configure document conversion, mileage and location defaults.';
        $registry['account']['description'] = 'User accounts, roles, permissions and access boundaries.';
    }
    return $registry;
}

function pa_settings_item_visible(array $item, callable $can, string $role): bool
{
    if (!empty($item['roles']) && !in_array($role, (array)$item['roles'], true)) {
        return false;
    }

    $permission = (string)($item['permission'] ?? '');
    return $permission === '' || (bool)$can($permission);
}

function pa_settings_visible_registry(array $registry, callable $can, string $role): array
{
    $visible = [];
    foreach ($registry as $categoryKey => $category) {
        $items = [];
        foreach (($category['items'] ?? []) as $itemKey => $item) {
            if (pa_settings_item_visible($item, $can, $role)) {
                $items[$itemKey] = $item;
            }
        }
        if ($items !== []) {
            $category['items'] = $items;
            $visible[$categoryKey] = $category;
        }
    }
    return $visible;
}

/** @return array{category_key:string,category:array,item_key:string,item:array}|null */
function pa_settings_find_tab(array $registry, string $tab): ?array
{
    foreach ($registry as $categoryKey => $category) {
        foreach (($category['items'] ?? []) as $itemKey => $item) {
            if (($item['tab'] ?? null) === $tab) {
                return [
                    'category_key' => $categoryKey,
                    'category' => $category,
                    'item_key' => $itemKey,
                    'item' => $item,
                ];
            }
        }
    }
    return null;
}

function pa_settings_item_href(array $item): string
{
    if (!empty($item['href'])) {
        return (string)$item['href'];
    }
    return '/?page=settings&tab=' . rawurlencode((string)($item['tab'] ?? ''));
}
