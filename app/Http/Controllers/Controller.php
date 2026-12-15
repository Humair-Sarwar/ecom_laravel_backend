<?php

namespace App\Http\Controllers;

use App\Models\Business;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function activeBusiness(?Request $request = null): ?Business
    {
        $req = $request ?? request();
        $biz = $req?->attributes->get('current_business');
        return $biz instanceof Business ? $biz : null;
    }

    protected function activeBusinessId(?Request $request = null): string
    {
        return (string) (auth()->id() ?? '');
    }

    protected function allowedBusinessIds(?Request $request = null): array
    {
        $userId = auth()->id();
        return $userId ? [(string) $userId] : [];
    }

    protected function activeTenantBusinessId(?Request $request = null): string
    {
        $biz = $this->activeBusiness($request);
        return $biz && $biz->id ? (string) $biz->id : '';
    }

    protected function isPrimaryBusinessInSchema(?Request $request = null): bool
    {
        $req = $request ?? request();
        $biz = $this->activeBusiness($req);
        $userId = auth()->id();
        if (!$biz || !$biz->id || !$userId) {
            return true;
        }

        $schemaName = $biz->schema_name ?: 'public';
        $ownedGroupIds = \App\Models\BusinessGroup::where('owner_id', $userId)
            ->where('status', 'active')
            ->pluck('id');

        $primaryBizId = Business::where(function ($q) use ($userId, $ownedGroupIds) {
                $q->where('owner_id', $userId);
                if ($ownedGroupIds->isNotEmpty()) {
                    $q->orWhereIn('business_group_id', $ownedGroupIds);
                }
            })
            ->where('status', 'active')
            ->where(function ($q) use ($schemaName) {
                if ($schemaName === 'public') {
                    $q->whereNull('schema_name')
                      ->orWhere('schema_name', '')
                      ->orWhere('schema_name', 'public');
                } else {
                    $q->where('schema_name', $schemaName);
                }
            })
            ->orderBy('id', 'asc')
            ->value('id');

        return !$primaryBizId || (string) $primaryBizId === (string) $biz->id;
    }

    protected function ensureTenantBusinessColumn(string $table): void
    {
        static $checked = [];
        $schema = (string) (request()?->attributes->get('tenant_schema') ?: 'public');
        $key = $schema . ':' . $table;
        if (isset($checked[$key])) {
            return;
        }
        $checked[$key] = true;

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable($table) && !\Illuminate\Support\Facades\Schema::hasColumn($table, 'tenant_business_id')) {
                \Illuminate\Support\Facades\Schema::table($table, function ($t) {
                    $t->string('tenant_business_id', 64)->nullable()->index();
                });
            }
        } catch (\Throwable $e) {
            // ignore if concurrent or unsupported
        }
    }

    protected function scopeTenantBusiness($query, string $table, ?Request $request = null)
    {
        $bizId = $this->activeTenantBusinessId($request);
        if ($bizId === '') {
            return $query;
        }
        $this->ensureTenantBusinessColumn($table);
        $col = $table . '.tenant_business_id';
        if ($this->isPrimaryBusinessInSchema($request)) {
            return $query->where(function ($q) use ($col, $bizId) {
                $q->where($col, $bizId)->orWhereNull($col);
            });
        }
        return $query->where($col, $bizId);
    }

    protected function assignTenantBusinessId($model, string $table, ?Request $request = null): void
    {
        $bizId = $this->activeTenantBusinessId($request);
        if ($bizId === '' || !$model) {
            return;
        }
        $this->ensureTenantBusinessColumn($table);
        $model->tenant_business_id = $bizId;
        $model->save();
    }
}
