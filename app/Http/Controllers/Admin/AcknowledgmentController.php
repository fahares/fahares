<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Acknowledgment;
use App\Models\AuditLog;
use App\Models\Page;
use App\Support\Jalali;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The panel's list of acknowledgments for the «سپاس‌گزاری» page (step 14.499): add, edit, hide, order and delete.
 */
class AcknowledgmentController extends Controller
{
    public function index()
    {
        $groups = Acknowledgment::ordered()->get()->groupBy('category');
        $page = Page::where('slug', 'thanks')->firstOrFail();

        return view('admin.acknowledgments.index', compact('groups', 'page'));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['position'] = (int) Acknowledgment::where('category', $data['category'])->min('position') - 1;
        $item = Acknowledgment::create($data);

        $this->audit($request, $item->id, 'create', null, $item->toArray());

        return back()->with('success', "«{$item->name}» افزوده شد.")->withFragment($item->category);
    }

    public function update(Request $request, Acknowledgment $acknowledgment)
    {
        $data = $this->validated($request);
        if ($data['category'] !== $acknowledgment->category) {
            $data['position'] = (int) Acknowledgment::where('category', $data['category'])->min('position') - 1;
        }
        $acknowledgment->fill($data);

        // only the changed fields, in their stored form, so the audit log's rollback can put them back
        $changed = array_keys($acknowledgment->getDirty());
        if ($changed) {
            $old = collect($acknowledgment->getRawOriginal())->only($changed)->all();
            $acknowledgment->save();
            $new = collect($acknowledgment->getAttributes())->only($changed)->all();
            $this->audit($request, $acknowledgment->id, 'update', $old, $new);
        }

        return back()->with('success', "«{$acknowledgment->name}» ذخیره شد.")->withFragment($acknowledgment->category);
    }

    public function destroy(Request $request, Acknowledgment $acknowledgment)
    {
        $old = $acknowledgment->toArray();
        $acknowledgment->delete();

        $this->audit($request, $old['id'], 'delete', $old, null);

        return back()->with('success', "«{$old['name']}» حذف شد.")->withFragment($old['category']);
    }

    public function move(Request $request, Acknowledgment $acknowledgment)
    {
        $direction = $request->validate(['direction' => 'required|in:up,down'])['direction'];
        $siblings = Acknowledgment::where('category', $acknowledgment->category)->ordered()->get()->values();
        $index = $siblings->search(fn ($s) => $s->id === $acknowledgment->id);
        $swap = $direction === 'up' ? $index - 1 : $index + 1;

        if ($index !== false && $swap >= 0 && $swap < $siblings->count()) {
            $ordered = $siblings->all();
            [$ordered[$index], $ordered[$swap]] = [$ordered[$swap], $ordered[$index]];
            DB::transaction(function () use ($ordered) {
                foreach ($ordered as $i => $s) {
                    $s->update(['position' => $i + 1]);
                }
            });
        }

        return back()->withFragment($acknowledgment->category);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(Acknowledgment::CATEGORIES))],
            'name' => 'required|string|max:255',
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
            'helped_on' => 'nullable|string|max:20',
            'url' => ['nullable', 'string', 'max:500', 'regex:#^(https?://|/)#'],
            'note' => 'nullable|string|max:2000',
            'is_visible' => 'nullable|boolean',
        ], [
            'url.regex' => 'پیوند باید با http، https یا / آغاز شود.',
        ]);

        $date = trim((string) ($data['helped_on'] ?? ''));
        $data['helped_on'] = $date === '' ? null : Jalali::parseDate($date);
        if ($date !== '' && $data['helped_on'] === null) {
            throw ValidationException::withMessages(['helped_on' => 'تاریخ را به شکل ۱۴۰۵/۹/۱۰ بنویسید.']);
        }
        $data['is_visible'] = $request->boolean('is_visible');

        return $data;
    }

    private function audit(Request $request, int $id, string $action, ?array $old, ?array $new): void
    {
        AuditLog::create([
            'user_id' => auth()->id(),
            'auditable_type' => Acknowledgment::class,
            'auditable_id' => $id,
            'action' => $action,
            'old_values' => $old,
            'new_values' => $new,
            'ip_address' => $request->ip(),
        ]);
    }
}
