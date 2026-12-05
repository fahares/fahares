@props(['data'])
{{-- A schema.org block (step 14.539); the JSON is escaped for a script element by Seo::json --}}
<script type="application/ld+json">
{!! \App\Support\Seo::json($data) !!}
</script>
