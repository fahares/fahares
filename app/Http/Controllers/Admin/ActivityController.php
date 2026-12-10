<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «فعالیت کاربران» (step 14.611): per user, how many items they approved, rejected or otherwise decided in a period,
 * how many other changes they made, and when they last did something; each number opens the audit log at that work.
 */
class ActivityController extends Controller
{
    public function index(Request $request)
    {
        $period = array_key_exists((string) $request->query('period'), AuditLogController::PERIODS) ? (string) $request->query('period') : '30';
        $since = now()->subDays((int) $period);

        $base = fn () => AuditLog::query()->whereNotNull('user_id')->whereNotIn('action', AuditLog::SYSTEM_ACTIONS)
            ->where('created_at', '>=', $since)
            // changes to accounts and roles are for those who manage users, as in the audit log
            ->when(! $request->user()->can('users.manage'), fn ($q) => $q->whereNotIn('auditable_type', [User::class, \App\Models\Role::class]));

        $rows = [];
        $add = function (string $column, $query) use (&$rows) {
            foreach ($query->groupBy('user_id')->select('user_id', DB::raw('COUNT(*) AS n'), DB::raw('MAX(created_at) AS last_at'))->get() as $r) {
                $rows[$r->user_id][$column] = (int) $r->n;
                $rows[$r->user_id]['last_at'] = max($rows[$r->user_id]['last_at'] ?? '', (string) $r->last_at);
            }
        };
        foreach (array_keys(AuditLog::DECISIONS) as $kind) {
            $add($kind, $base()->decision($kind));
        }
        $add('total', $base());

        $users = User::whereIn('id', array_keys($rows))->get(['id', 'name', 'email'])->keyBy('id');
        $activity = collect($rows)
            ->filter(fn ($r, $id) => $users->has($id))
            ->map(function ($r, $id) use ($users) {
                $decisions = array_sum(array_intersect_key($r, AuditLog::DECISIONS));

                return $r + array_fill_keys(array_keys(AuditLog::DECISIONS), 0)
                    + ['user' => $users[$id], 'other' => ($r['total'] ?? 0) - $decisions];
            })
            ->sortByDesc(fn ($r) => [array_sum(array_intersect_key($r, AuditLog::DECISIONS)), $r['total'] ?? 0])
            ->values();

        return view('admin.activity.index', compact('activity', 'period'));
    }
}
