{{-- The doubtful share of a chart (Insights::centuryLayers): $layers, $unit («نسخه» …), $what («تاریخ کتابتشان» …) --}}
@if($layers['doubtful'] > 0)
    {{ __(':n :unit (:share٪) :what را با تردید («محتملاً»، «؟») دارند و کم‌رنگ آمده‌اند.', ['n' => \App\Support\Num::num($layers['doubtful']), 'unit' => $unit, 'share' => \App\Support\Num::digits(str_replace('.', '٫', (string) $layers['doubtful_share'])), 'what' => $what]) }}
@endif
