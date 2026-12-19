@props(['level' => null, 'hedge' => null, 'title' => null])

{{-- The catalogue's doubt about a value (backlog item 18, docs/plans/certainty-policy.md, Certainty::mark) --}}
{!! \App\Support\Certainty::mark($level, $hedge, $title, (string) $attributes->get('class')) !!}
