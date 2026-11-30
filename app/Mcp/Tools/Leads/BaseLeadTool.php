<?php

namespace App\Mcp\Tools\Leads;

use App\Mcp\Tools\BaseDbTool;
use App\Models\Admin;
use App\Models\Module;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

abstract class BaseLeadTool extends BaseDbTool
{
    protected function allows(Request $request, string $scope): bool
    {
        $admin = $request->user('mcp');

        return $admin instanceof Admin
            && Module::enabled('leads')
            && parent::allows($request, $scope)
            && ! $admin->getAttribute('must_change_password')
            && $admin->is_active
            && $this->shouldRegister();
    }

    public function shouldRegister(): bool
    {
        return Module::enabled('leads') && parent::shouldRegister();
    }

    protected function actor(Request $request): Admin
    {
        $admin = $request->user('mcp');
        if (! $admin instanceof Admin) {
            throw new AuthenticationException;
        }

        return $admin;
    }

    /** @return array<string, mixed> */
    protected function contactSchema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Lead or business name.')->max(255),
            'phone' => $schema->string()->nullable()->max(100),
            'email' => $schema->string()->nullable()->max(254),
            'address' => $schema->string()->nullable()->max(1000),
            'website' => $schema->string()->nullable()->max(2048),
            'maps_url' => $schema->string()->nullable()->max(2048),
            'category' => $schema->string()->nullable()->max(255),
            'rating' => $schema->number()->nullable()->min(0)->max(5),
            'review_count' => $schema->integer()->nullable()->min(0)->max(2147483647),
            'query' => $schema->string()->nullable()->max(255),
            'details' => $schema->object([
                'description' => $schema->string()->nullable()->max(5000),
                'hours' => $schema->array()->items($schema->string()->max(500))->max(14),
                'images' => $schema->array()->items($schema->string())->max(10),
                'socials' => $schema->object(collect(['facebook', 'instagram', 'linkedin', 'twitter', 'youtube', 'tiktok'])->mapWithKeys(fn (string $key): array => [$key => $schema->string()])->all()),
                'latitude' => $schema->number()->nullable()->min(-90)->max(90),
                'longitude' => $schema->number()->nullable()->min(-180)->max(180),
            ])->nullable(),
        ];
    }
}
