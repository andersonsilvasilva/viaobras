<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

// Tudo que toca o banco roda com migrate:fresh no 'viaobras_testing' + transação por teste.
pest()->use(RefreshDatabase::class)->in(
    'Feature/Database',
    'Feature/Diary',
    'Feature/Finance',
    'Feature/Overview',
    'Feature/Models',
    'Feature/Auth',
    'Feature/Tenancy',
    'Feature/Access',
    'Feature/Audit',
    'Feature/Provisioning',
    'Feature/Registry',
    'Feature/Teams',
    'Feature/References',
    'Feature/Budgets',
    'Feature/Catalog',
    'Feature/Contracts',
    'Feature/Planning',
    'Feature/Supplies',
    'Feature/Platform',
    'Feature/Notifications',
);
