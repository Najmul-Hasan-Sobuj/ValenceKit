<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class McpUsageLog extends Model
{
    protected $fillable = [
        'token_used',
        'user_id',
        'admin_id',
        'ip_address',
        'user_agent',
        'endpoint',
        'rpc_method',
        'tool_name',
        'mcp_is_error',
        'auth_method',
        'oauth_client_id',
        'scopes', 'response_status', 'duration_ms', 'request_id',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Admin, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'mcp_is_error' => 'boolean',
        ];
    }
}
