<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class IntegrationConnection extends Model
{
    public const PROVIDERS = ['xero', 'quickbooks', 'accurate', 'odoo', 'sap'];

    protected $connection = 'mongodb';

    protected $collection = 'integration_connections';

    protected $hidden = ['credentials_encrypted'];

    protected $fillable = [
        'provider',
        'name',
        'base_url',
        'company_id',
        'is_active',
        'credentials_encrypted',
        'sync_settings',
        'last_synced_at',
        'last_sync_summary',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
    ];
}
