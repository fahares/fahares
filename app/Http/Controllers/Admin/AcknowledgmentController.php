<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Acknowledgment;
use App\Models\AuditLog;
use App\Models\Page;
use App\Support\Jalali;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The panel's list of acknowledgments for the «سپاس‌گزاری» page (step 14.499): add, edit, hide, order and delete.
 * One list in one order; each may have several categories (step 14.501).
 */
class AcknowledgmentController extends Controller
{
    public function index()
    {
        $items = Acknowledgment::ordered()->get();
        $page = Page::where('slug', 'thanks')->firstOrFail();

        return view('admin.acknowledgments.index', compact('items', 'page'));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['position'] = (int) Acknowledgment::min('position') - 1;
        $item = Acknowledgment::create($data);

        $this->audit($request, $item->id, 'create', null, $this->values($item, array_keys($data)));

        return back()->with('success', "«{$item->name}» افزوده شد.")->withFragment("ack{$item->id}");
    }

    public function update(Request $request, Acknowledgment $acknowledgment)
    {
        $acknowledgment->fill($this->validated($request));

        // only the changed fields, so the audit log's rollback can put them back
        $changed = array_keys($acknowledgment->getDirty());
        if ($changed) {
            $old = $this->values($acknowledgment, $changed, true);
            $acknowledgment->save();
            $this->audit($request, $acknowledgment->id, 'update', $old, $this->values($acknowledgment, $changed));
        }

        return back()->with('success', "«{$acknowledgment->name}» ذخیره شد.")->withFragment("ack{$acknowledgment->id}");
    }

    public function destroy(Request $request, Acknowledgment $acknowledgment)
    {
        $old = $acknowledgment->toArray();
        $acknowledgment->delete();

        $this->audit($request, $old['id'], 'delete', $old, null);

        return back()->with('success', "«{$old['name']}» حذف شد.");
    }

    public function move(Request $request, Acknowledgment $acknowledgment)
    {
        $direction = $request->validate(['direction' => 'required|in:up,down'])['direction'];
        $list = Acknowledgment::ordered()->get()->values();
        $index = $list->search(fn ($s) => $s->id === $acknowledgment->id);
        $swap = $direction === 'up' ? $index - 1 : $index + 1;

        if ($index !== false && $swap >= 0 && $swap < $list->count()) {
            $ordered = $list->all();
            [$ordered[$index], $ordered[$swap]] = [$ordered[$swap], $ordered[$index]];
            DB::transaction(function () use ($ordered) {
                foreach ($ordered as $i => $s) {
                    $s->update(['position' => $i + 1]);
                }
            });
        }

        return back()->withFragment("ack{$acknowledgment->id}");
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'categories' => 'required|array|min:1',
            'categories.*' => ['string', Rule::in(array_keys(Acknowledgment::CATEGORIES))],
            'name' => 'required|string|max:255',
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
            'helped_on' => 'nullable|string|max:20',
            'url' => ['nullable', 'string', 'max:500', 'regex:#^(https?://|/)#'],
            'note' => 'nullable|string|max:2000',
            'is_visible' => 'nullable|boolean',
        ], [
            'categories.required' => 'دست‌کم یک دسته را برگزینید.',
            'url.regex' => 'پیوند باید با http، https یا / آغاز شود.',
        ]);

        // in the page's order, without repeats
        $data['categories'] = array_values(array_intersect(array_keys(Acknowledgment::CATEGORIES), $data['categories']));

        $date = trim((string) ($data['helped_on'] ?? ''));
        $data['helped_on'] = $date === '' ? null : Jalali::parseDate($date);
        if ($date !== '' && $data['helped_on'] === null) {
            throw ValidationException::withMessages(['helped_on' => 'تاریخ را به شکل ۱۴۰۵/۹/۱۰ بنویسید.']);
        }
        $data['is_visible'] = $request->boolean('is_visible');

        return $data;
    }

    /** The given fields as the model casts them (the date as Y-m-d), now or before the unsaved changes. */
    private function values(Acknowledgment $item, array $fields, bool $original = false): array
    {
        return collect($fields)->mapWithKeys(function ($field) use ($item, $original) {
            $value = $original ? $item->getOriginal($field) : $item->getAttribute($field);

            return [$field => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value];
        })->all();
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
