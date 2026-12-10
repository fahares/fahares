{{-- «راهنمای مشارکت» (step 14.620): how a reader corrects, adds to and asks about the site's records, in nine
     sections with screenshots. Each figure has a computer and a phone shot (<x-guide.figure>, the pins' places in
     App\Support\ContributeGuide); the reader picks one for the whole page, kept in localStorage. --}}
@extends('layouts.app')
@use('App\Support\Num')

@section('title', __('راهنمای مشارکت') . ' | ' . __('فهارس'))
@section('meta_description', __('راهنمای تصویری مشارکت در فهارس: پیشنهاد اصلاح، یادداشت، اصلاح متن منابع، تصحیح جمعی و پیگیری پیشنهادها.'))

@section('content')
@php
    // each figure's legend, one sentence a key; a phone's own legend where its pins differ (null: the computer's)
    $legends = [
        'door' => ['desktop' => [__(':label: برای اصلاح یکی از نوشته‌های صفحه، مثل تاریخ، نام یا شماره. پنجره بسته می‌شود، مدادهای کنار نوشته‌ها پررنگ می‌شوند و روی مداد همان نوشته می‌زنید. :link', ['link' => '<a href="#s2" class="text-cinnabar hover:underline">' . e(__('بخش ۲')) . '</a>', 'label' => '<b>«' . e(__('یک مقدار غلط است یا جا افتاده')) . '»</b>']), __(':label: برای افزودن یادداشت، تصویر، چاپ یا پژوهشی دربارۀ نسخه، یا معرفی آن در فهرستی دیگر. :link', ['link' => '<a href="#s3" class="text-cinnabar hover:underline">' . e(__('بخش ۳')) . '</a>', 'label' => '<b>«' . e(__('چیزی می‌دانم که در صفحه نیست')) . '»</b>']), __(':label: وقتی حرفتان دربارۀ یک نوشته نیست و دربارۀ خود نسخه است؛ مثلاً اینکه این نسخه دو بار در فهارس آمده، یا زیر اثر نادرستی ثبت شده است. زیر عنوان هر کارت مثالی کوتاه آمده است. :link', ['link' => '<a href="#s4" class="text-cinnabar hover:underline">' . e(__('بخش ۴')) . '</a>', 'label' => '<b>«' . e(__('دربارۀ کل این نسخه')) . '»</b>']), __(':label: برای هر نکته‌ای که در هیچ‌کدام از این‌ها نمی‌گنجد. آن را به زبان خودتان بنویسید.', ['label' => '<b>«' . e(__('چیز دیگری')) . '»</b>'])], 'mobile' => null],
        'page' => ['desktop' => [__('کنار بیشتر نوشته‌های صفحه یک مداد کم‌رنگ هست، که وقتی نشانگر موس روی آن سطر برود پررنگ می‌شود. روی مداد کنار همان نوشته‌ای بزنید که غلط است؛ اینجا «تاریخ کتابت».'), __('مدادها را پیدا نمی‌کنید؟ «مشارکت در این صفحه» را بزنید و «یک مقدار غلط است یا جا افتاده» را برگزینید تا همه پررنگ شوند. پس از کار، «پایان اصلاح فیلدها» آن‌ها را به حال اول برمی‌گرداند.')], 'mobile' => [__('کنار بیشتر نوشته‌ها یک مداد کم‌رنگ هست. روی مداد کنار همان نوشته‌ای بزنید که غلط است؛ اینجا «تاریخ کتابت».'), __('مدادها را خوب نمی‌بینید؟ دکمۀ گرد پایین صفحه را بزنید و «یک مقدار غلط است یا جا افتاده» را برگزینید تا همه پررنگ شوند.')]],
        'form' => ['desktop' => [__('بالای فرم آمده که اکنون در فهارس چه نوشته شده است. زیر آن، در «مقدار درست»، صورت درست را بنویسید.'), __('بگویید از کجا می‌دانید: غلط تایپی است، خودتان نسخه را دیده‌اید، یا در فهرست یا منبع دیگری خوانده‌اید. اگر از منبعی است، نام و شمارۀ صفحه‌اش را هم بیاورید تا بررسی آسان‌تر شود.'), __('اگر می‌خواهید پس از پذیرفته شدن پیشنهاد نامتان کنار آن در سایت بیاید، این گزینه را نگه دارید و نام را همان‌گونه که می‌خواهید دیده شود بنویسید. نام وقتی نشان داده می‌شود که ایمیلتان را تأیید کرده باشید.'), __('«ادامه» را بزنید. اگر هنوز وارد سایت نشده‌اید، در این مرحله با ایمیل یا حساب گوگل وارد می‌شوید و آنچه نوشته‌اید نگه داشته می‌شود. اگر وارد شده‌اید، به‌جای «ادامه» دکمۀ «ارسال پیشنهاد» را می‌بینید.')], 'mobile' => null],
        'note' => ['desktop' => [__(':label نوع یادداشت را می‌پرسد و فرم بر پایۀ آن عوض می‌شود. نکته‌ای که خودتان در نسخه دیده‌اید، مثلاً یادداشتی در حاشیۀ یک برگ: «مشاهده و نکتۀ پژوهشی». فهرست دیگری که این نسخه را معرفی کرده: «معرفی در فهرست یا کتاب‌شناسی دیگر». چاپ سنگی، چاپ حروفی یا تصحیح: «چاپ یا تصحیح منتشرشده». مقاله، کتاب یا پایان‌نامه: «پژوهش یا منبع مرتبط». پیوند تصویر نسخه در یک مخزن دیجیتال، یا عکس چند برگ آن: «تصویر دیجیتال».', ['label' => '<b>«' . e(__('چه چیزی؟')) . '»</b>']), __('خانه‌های فرم را پر کنید. خانه‌های ستاره‌دار لازم‌اند و بقیه اختیاری. هر چه نشانی دقیق‌تر باشد (جلد، صفحه، برگ یا پیوند)، بررسی آسان‌تر است.'), __('اگر می‌خواهید نامتان کنار یادداشت بیاید، این گزینه را نگه دارید و نام را همان‌گونه که می‌خواهید دیده شود بنویسید.'), __('«ادامه» را بزنید. اگر هنوز وارد سایت نشده‌اید، در این مرحله با ایمیل یا حساب گوگل وارد می‌شوید و آنچه نوشته‌اید نگه داشته می‌شود.')], 'mobile' => null],
        'pub' => ['desktop' => [__('یادداشتی که پذیرفته شود، در بخش «یادداشت‌ها و منابع پژوهشی» صفحه می‌آید، زیر نام نوع خودش.'), __('زیر آن نام شما و تاریخ پذیرفته شدن یادداشت می‌آید. اگر نخواسته باشید نامتان بیاید، به‌جای آن «یکی از پژوهشگران» نوشته می‌شود.'), __('گاهی داور هم نکته‌ای بر یادداشت می‌افزاید، مثلاً سپاسی یا توضیحی دربارۀ آنچه بررسی کرده است.')], 'mobile' => null],
        'rel' => ['desktop' => [__('بالای فرم، کارتی که برگزیده‌اید دیده می‌شود. اگر کارت دیگری درست‌تر است، «→ گزینۀ دیگری» را بزنید.'), __('بعضی کارت‌ها چند حالت دارند. اینجا یا کاتب همان کسی است که در فهارس صفحه دارد، یا کاتب دیگری هم در کتابت سهم داشته است. حالت درست را برگزینید.'), __('نشان دهید با چه کسی یا چه چیزی پیوند دارد: نام شخص یا عنوان اثر را بنویسید و از فهرستی که باز می‌شود برگزینید، یا پیوند صفحه‌اش در فهارس را بچسبانید. برای نسخه، پیوند یا شمارۀ صفحۀ آن را بنویسید، مثلاً :address.', ['address' => '<span dir="ltr">fahares.net/m/1234</span>']), __('بگویید از کجا می‌دانید. اگر از منبعی است، نام آن و شمارۀ صفحه‌اش را در «توضیح» بنویسید تا بررسی آسان‌تر شود. گزینۀ نام و دکمۀ «ادامه» همانند فرم‌های دیگر است.')], 'mobile' => null],
        'src' => ['desktop' => [__('این نشانه کنار نام فهرست یعنی متن را هوشواره با تطبیق شمارۀ نسخه پیدا کرده و هنوز کسی آن را بازبینی نکرده است. نشانگر را روی آن ببرید یا رویش بزنید.'), __('پیش از گزارش، با «تصویر برگه» خود برگۀ چاپی را ببینید: آیا شمارۀ نسخه، عنوان و نشانی‌هایش با همین نسخه می‌خواند؟'), __('اگر نمی‌خواند، «گزارش نشانی نادرست» را بزنید.')], 'mobile' => [__('این نشانه کنار نام فهرست یعنی متن را هوشواره با تطبیق شمارۀ نسخه پیدا کرده و هنوز کسی آن را بازبینی نکرده است. رویش بزنید. پیش از گزارش، با دکمۀ «تصویر برگه» در زیر آن، خود برگۀ چاپی را ببینید: آیا شمارۀ نسخه، عنوان و نشانی‌هایش با همین نسخه می‌خواند؟'), __('اگر نمی‌خواند، «گزارش نشانی نادرست» را بزنید.')]],
        'addr' => ['desktop' => [__('بالای فرم، نشانی‌ای که اکنون در فهارس ثبت شده است دیده می‌شود.'), __('اگر متن از همین فهرست است ولی جلد یا صفحه‌اش غلط است، جلد و صفحۀ درست را بنویسید: صفحه‌ای که مدخل این نسخه از آن آغاز می‌شود.'), __('اگر این نسخه اصلاً در این فهرست نیامده است، این گزینه را بزنید.'), __('بگویید از کجا می‌دانید، مثلاً اینکه برگه را دیده‌اید یا فهرست را در دست دارید. گزینۀ نام و دکمۀ «ادامه» همانند فرم‌های دیگر است.')], 'mobile' => null],
        'pick' => ['desktop' => [__('تکه‌ای را که غلط است برگزینید، با موس یا با نگه داشتن انگشت روی آن. اینجا در متن سایت «ب ه سرداران» آمده، و در برگۀ چاپی «به سرداران» است.'), __('زیر تکۀ برگزیده سه دکمه می‌آید. «اصلاح متن» را بزنید. اگر وارد سایت نشده‌اید، نخست به صفحۀ ورود می‌روید، و پس از ورود به همین صفحه برمی‌گردید و جعبۀ اصلاح باز است.')], 'mobile' => null],
        'fix' => ['desktop' => [__('تکه را همان‌گونه بنویسید که درست است. واژه‌هایی که به آن‌ها دست نزنید، در متن همان‌گونه می‌مانند.'), __('بگویید غلط از کجاست. اگر متن سایت با برگۀ چاپی فرق دارد، «غلط تایپی یا خطای اسکن» را بزنید: متن درست می‌شود. اگر خود چاپ غلط دارد، «غلط چاپی در خود منبع» را بزنید: متن همان‌گونه که چاپ شده می‌ماند، و درستش به شکل «[کذا؛ درست: …]» کنار آن می‌آید.'), __('اگر خواستید، توضیح یا گواهی بنویسید، مثلاً «در برگۀ چاپی چنین است».'), __('نامی که می‌خواهید کنار اصلاح بیاید. اگر خالی بماند، «یک پژوهشگر» نوشته می‌شود.'), __('«بفرست» را بزنید. اصلاح پس از داوری در متن می‌نشیند.')], 'mobile' => [__('تکه را همان‌گونه بنویسید که درست است. واژه‌هایی که به آن‌ها دست نزنید، در متن همان‌گونه می‌مانند.'), __('بگویید غلط از کجاست. اگر متن سایت با برگۀ چاپی فرق دارد، «غلط تایپی یا خطای اسکن» را بزنید: متن درست می‌شود. اگر خود چاپ غلط دارد، «غلط چاپی در خود منبع» را بزنید: متن همان‌گونه که چاپ شده می‌ماند، و درستش به شکل «[کذا؛ درست: …]» کنار آن می‌آید.'), __('اگر خواستید، توضیح یا گواهی بنویسید، مثلاً «در برگۀ چاپی چنین است»، و نامی که می‌خواهید کنار اصلاح بیاید. اگر نام خالی بماند، «یک پژوهشگر» نوشته می‌شود.'), __('«بفرست» را بزنید. اصلاح پس از داوری در متن می‌نشیند.')]],
        'queues' => ['desktop' => [__('در منوی سایت «اصلاحات و تعلیقات» را بزنید و به بخش «تصحیح جمعی» بروید. هر کادر یک دسته پرسش است، با شمار موردهایی که هنوز مانده است.'), __('«شروع» را بزنید تا نخستین مورد آن دسته بیاید.')], 'mobile' => null],
        'card' => ['desktop' => [__('اگر در کتابخانه، سده یا موضوعی کار می‌کنید، از «حوزۀ خود را برگزینید» آن را برگزینید تا فقط موردهای همان حوزه بیاید.'), __('پرسش هر مورد بالای آن است، با راهنمایی کوتاه دربارۀ اینکه چه را با چه بسنجید.'), __('نسخه، همان‌گونه که در فهارس ثبت شده است.'), __('برگۀ فهرست چاپی، که با «بزرگ‌نمایی برگه» بزرگ می‌شود. متنی که ماشین از آن خوانده هم زیرش هست.'), __('پاسخ را بزنید. اگر نسخه در صفحۀ دیگری از همین فهرست آمده است، «در صفحۀ دیگری از همین فهرست است» را بزنید و نشانی درست را بنویسید. با «افزودن مستند یا توضیح» می‌توانید دلیلتان را هم بنویسید.'), __('مطمئن نیستید؟ حدس نزنید: «نمی‌دانم؛ مورد بعدی» را بزنید.')], 'mobile' => null],
        'footer' => ['desktop' => [__('پایین هر صفحه، «گزارش اشکال یا پیشنهاد» پنجرۀ گزارش را باز می‌کند. اگر وارد سایت شده‌اید، همین را در منوی حساب خود هم دارید.'), __('«تماس با ما» صفحۀ تماس را باز می‌کند.')], 'mobile' => null],
        'feedback' => ['desktop' => [__('موضوع را برگزینید: اشکال فنی، خطا در داده‌های همین صفحه، پیشنهاد برای سایت، درخواست آمار یا نمودار تازه، یا موارد دیگر.'), __('بنویسید چه دیدید و انتظار چه داشتید. نشانی صفحه‌ای که در آن بودید خودش همراه گزارش می‌رود، و اگر خواستید، تا دو تصویر صفحه هم می‌توانید بیفزایید.'), __('اگر وارد سایت نشده‌اید و پاسخ می‌خواهید، نام و ایمیل خود را هم بنویسید. سپس «ارسال» را بزنید.')], 'mobile' => null],
        'contact' => ['desktop' => [__('ایمیل و شماره‌های گروه فهارس، با پیوند واتساپ، تلگرام و ایتا.'), __('یا پیامتان را همین‌جا بنویسید: نام، ایمیل برای پاسخ، موضوع (اختیاری) و متن پیام.'), __('«ارسال پیام» را بزنید. پاسخ به ایمیلی می‌رسد که نوشته‌اید.')], 'mobile' => null],
        'my' => ['desktop' => [__('در منوی حساب خود «پیشنهادهای من» را بزنید. بالای صفحه شمار پیشنهادهای شما آمده است: همه، تأییدشده، مقدار منتخب و در انتظار داوری.'), __('هر پیشنهاد نشانی دارد که وضع آن را می‌گوید. «در انتظار داوری» یعنی هنوز کسی به آن نرسیده است.'), __('تا داوری نشده، می‌توانید پیشنهاد را «ویرایش» کنید یا «پس بگیرید». نامی را هم که کنار پیشنهاد منتشر می‌شود همین‌جا می‌توانید عوض کنید.'), __('«مقدار منتخب» یعنی پیشنهاد پذیرفته شد و جای مقدار پیشین نشست. اگر داوران آن را درست بدانند ولی مقدار پیشین را هم نگه دارند، «قول دیگر» می‌شود و کنار آن در صفحه می‌آید.'), __('داوران گاهی یادداشتی هم می‌نویسند. اگر پیشنهادی «رد شد»، یادداشت داور می‌گوید چرا، و با «ویرایش و ارسال دوباره» می‌توانید آن را کامل کنید و دوباره بفرستید.')], 'mobile' => null],
    ];
@endphp
<article class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-10"
         x-data="{ dev: (() => { try { return localStorage.getItem('guide-dev') } catch (e) { return null } })() || (matchMedia('(max-width: 640px), (pointer: coarse)').matches ? 'mobile' : 'desktop'),
                    pick(d) { this.dev = d; try { localStorage.setItem('guide-dev', d) } catch (e) {} } }"
         data-contribute-guide>

    <nav class="flex items-center gap-2 text-xs text-muted" aria-label="{{ __('مسیر') }}">
        <a href="{{ route('home') }}" class="hover:text-cinnabar">{{ __('فهارس') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('contributions.index') }}" class="hover:text-cinnabar">{{ __('اصلاحات و تعلیقات') }}</a>
        <span aria-hidden="true">/</span>
        <span class="text-ink font-semibold truncate">{{ __('راهنمای مشارکت') }}</span>
    </nav>

    <header class="text-center space-y-3">
        <h1 class="font-naskh text-[26px] sm:text-[36px] font-bold leading-[1.6] text-ink">{{ __('راهنمای مشارکت') }}</h1>
        <p class="text-muted leading-8 max-w-2xl mx-auto">{{ __('فهارس را پژوهشگران و خوانندگانش کامل‌تر و درست‌تر می‌کنند. این راهنما با تصویر نشان می‌دهد که خطایی را چگونه گزارش کنید، چیزی را که می‌دانید چگونه بیفزایید، و پس از فرستادن چه می‌شود.') }}</p>
    </header>

    <nav class="p-4 sm:p-5 bg-surface border border-line rounded-sm text-sm" aria-label="{{ __('در این راهنما') }}">
        <b class="text-cinnabar">{{ __('در این راهنما') }}</b>
        <ol class="mt-2 p-0 list-none space-y-1">
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('1') }}.</span><a href="#s1" class="text-cinnabar hover:underline">{{ __('همه از یک در: «مشارکت در این صفحه»') }}</a></li>
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('2') }}.</span><a href="#s2" class="text-cinnabar hover:underline">{{ __('دیدید چیزی درست نیست؟ اصلاحش را پیشنهاد کنید') }}</a></li>
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('3') }}.</span><a href="#s3" class="text-cinnabar hover:underline">{{ __('چیزی بیشتر از فهرست می‌دانید؟ یادداشت بگذارید') }}</a></li>
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('4') }}.</span><a href="#s4" class="text-cinnabar hover:underline">{{ __('حرفتان دربارۀ کل نسخه است؟ تکرار، کاتب، پیوند با نسخه‌ها و آثار دیگر') }}</a></li>
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('5') }}.</span><a href="#s5" class="text-cinnabar hover:underline">{{ __('متن فهرستِ کنار نسخه به آن نمی‌خورد؟') }}</a></li>
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('6') }}.</span><a href="#s6" class="text-cinnabar hover:underline">{{ __('متن منبعی غلط خوانده شده؟ همان‌جا درستش کنید') }}</a></li>
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('7') }}.</span><a href="#s7" class="text-cinnabar hover:underline">{{ __('چند دقیقه وقت دارید؟ در تصحیح جمعی شرکت کنید') }}</a></li>
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('8') }}.</span><a href="#s8" class="text-cinnabar hover:underline">{{ __('حرف دیگری دارید؟ با ما در میان بگذارید') }}</a></li>
            <li class="flex gap-2"><span class="text-muted">{{ Num::digits('9') }}.</span><a href="#s9" class="text-cinnabar hover:underline">{{ __('پیشنهاد شما پس از فرستادن کجا می‌رود؟') }}</a></li>
        </ol>
    </nav>

    {{-- the device switch: one choice for the whole page --}}
    <div class="sticky top-[81px] z-20 -my-4 py-2 flex items-center justify-end gap-2 bg-paper/95 text-xs text-muted">
        <span>{{ __('تصویرها برای:') }}</span>
        <div class="inline-flex p-0.5 rounded-full border border-line bg-surface" role="group" aria-label="{{ __('تصویرها برای') }}">
            <button type="button" @click="pick('desktop')" :aria-pressed="dev === 'desktop'" :class="dev === 'desktop' ? 'bg-ink text-surface' : 'text-muted'"
                    class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full cursor-pointer">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="1"/><path d="M8 20h8M12 16v4"/></svg>{{ __('رایانه') }}
            </button>
            <button type="button" @click="pick('mobile')" :aria-pressed="dev === 'mobile'" :class="dev === 'mobile' ? 'bg-ink text-surface' : 'text-muted'"
                    class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full cursor-pointer">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/></svg>{{ __('گوشی') }}
            </button>
        </div>
    </div>

<section id="s1" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('1') }}.</span>{{ __('همه از یک در: «مشارکت در این صفحه»') }}</h2>
    <p class="text-muted leading-8">{{ __('در صفحۀ هر نسخه، اثر، شخص، کتابخانه و فهرست، دکمۀ «مشارکت در این صفحه» هست؛ در رایانه در نوار بالای صفحه، و در گوشی به‌صورت دکمه‌ای گرد پایین صفحه. این دکمه پنجرۀ «چه می‌خواهید بگویید؟» را باز می‌کند و همۀ راه‌های مشارکت در آن صفحه از همین‌جا آغاز می‌شوند.') }}</p>
    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <x-guide.figure name="door" :alt="__('پنجرۀ «چه می‌خواهید بگویید؟» با گزینه‌های مشارکت')" :legend="$legends['door']" />
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('اگر گزینه‌ای را اشتباه برگزیدید، در فرم بعدی «→ گزینۀ دیگری» شما را به همین پنجره برمی‌گرداند.') }}</p>
    </div>
  </section>

  <section id="s2" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('2') }}.</span>{{ __('دیدید چیزی درست نیست؟ اصلاحش را پیشنهاد کنید') }}</h2>
    <p class="text-muted leading-8">{{ __('در فهارس، اطلاعات صدها هزار نسخۀ خطی از فهرست‌ها و منابع گوناگون گرد آمده است و ناگزیر خطا هم در آن هست: تاریخی که غلط چاپ شده، نام کاتبی که درست خوانده نشده، شماره‌ای که جابه‌جا شده. اگر به خطایی برخوردید، لازم نیست جای دیگری بروید: همان‌جا، کنار همان نوشته، پیشنهادتان را بنویسید.') }}</p>
    <div class="flex flex-wrap gap-2">
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('تاریخ کتابت غلط است') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('نام مؤلف یا کاتب درست نیست') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('شمارۀ نسخه جابه‌جاست') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('خط یا شمار برگ‌ها نادرست است') }}</span>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('1') }}</span>{{ __('کنار نوشتۀ نادرست، روی مداد بزنید') }}</h3>
      <x-guide.figure name="page" :alt="__('صفحۀ یک نسخه در فهارس، با مداد کنار تاریخ کتابت')" :legend="$legends['page']" />
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('2') }}</span>{{ __('صورت درست و دلیلتان را بنویسید') }}</h3>
      <x-guide.figure name="form" :alt="__('فرم پیشنهاد اصلاح تاریخ کتابت')" :legend="$legends['form']" />
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('هر مداد فقط همان یک نوشته را اصلاح می‌کند. اگر چند جای صفحه غلط است، برای هر کدام از مداد خودش پیشنهاد بدهید.') }}</p>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('3') }}</span>{{ __('بعد چه می‌شود؟') }}</h3>
      <div class="grid sm:grid-cols-3 gap-px bg-line border border-line rounded-sm overflow-hidden">
        <div class="p-3 bg-surface text-center text-sm leading-7"><b class="block text-cinnabar">{{ __('فرستادید') }}</b>{{ __('پیشنهادتان در «پیشنهادهای من» دیده می‌شود. تا بررسی نشده، می‌توانید ویرایشش کنید یا پس بگیرید.') }}</div>
        <div class="p-3 bg-surface text-center text-sm leading-7"><b class="block text-cinnabar">{{ __('بررسی می‌شود') }}</b>{{ __('ویراستاران فهارس آن را با منابع می‌سنجند و اگر پرسشی داشته باشند، برایتان پیام می‌فرستند.') }}</div>
        <div class="p-3 bg-surface text-center text-sm leading-7"><b class="block text-cinnabar">{{ __('در صفحه می‌نشیند') }}</b>{{ __('اگر پذیرفته شود، یا جای نوشتۀ پیشین را می‌گیرد یا کنار آن «قول دیگر» ثبت می‌شود. اگر خواسته باشید، نامتان در «اصلاحات و تعلیقات» می‌آید.') }}</div>
      </div>
    </div>
  </section>

  <section id="s3" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('3') }}.</span>{{ __('چیزی بیشتر از فهرست می‌دانید؟ یادداشت بگذارید') }}</h2>
    <p class="text-muted leading-8">{{ __('فهرست‌ها همه چیز را نگفته‌اند. شاید در برگی از نسخه یادداشتی دیده‌اید که در شناسنامه نیامده، یا می‌دانید این نسخه در فهرست دیگری هم معرفی شده، چاپ شده یا پژوهشی دربارۀ آن هست. این‌ها را می‌توانید به‌صورت یادداشت به صفحه بیفزایید. اصلاح (بخش ۲) چیزی را که در صفحه نوشته شده درست می‌کند؛ یادداشت چیزی تازه کنار آن می‌گذارد.') }}</p>
    <div class="flex flex-wrap gap-2">
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('در برگی از نسخه یادداشتی هست') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('فهرست دیگری آن را معرفی کرده') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('چاپ یا تصحیح شده است') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('مقاله یا کتابی دربارۀ آن هست') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('تصویر نسخه را دارید') }}</span>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('1') }}</span>{{ __('«چیزی می‌دانم که در صفحه نیست» را بزنید') }}</h3>
      <p class="m-0 leading-8 text-ink">{!! __('در پنجرۀ «چه می‌خواهید بگویید؟» (:link) این کارت را برگزینید. پایین صفحه هم، در بخش «یادداشت‌ها و منابع پژوهشی» یا در کادر «شما هم می‌توانید بیفزایید»، دکمۀ «افزودن یادداشت یا منبع» همین فرم را باز می‌کند.', ['link' => '<a href="#s1" class="text-cinnabar hover:underline">' . e(__('بخش ۱')) . '</a>']) !!}</p>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('2') }}</span>{{ __('بگویید چه چیزی است و آن را بنویسید') }}</h3>
      <x-guide.figure name="note" :alt="__('فرم افزودن یادداشت یا منبع')" :legend="$legends['note']" />
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('برای «تصویر دیجیتال» می‌توانید تا چهار عکس از برگ‌های نسخه بارگذاری کنید، مثلاً برگ نخست و ترقیمه. باید تأیید کنید که عکس را خودتان گرفته‌اید یا اجازۀ انتشارش را دارید. عکس‌های بزرگ پیش از ارسال کوچک می‌شوند.') }}</p>
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('صفحه‌های اثر، شخص، کتابخانه و فهرست هم همین فرم را دارند، با گزینه‌هایی اندکی دیگر؛ مثلاً در صفحۀ کتابخانه «پیوند مخزن دیجیتال یا فهرست برخط» هم هست.') }}</p>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('3') }}</span>{{ __('یادداشت شما در صفحه') }}</h3>
      <x-guide.figure name="pub" :alt="__('یک یادداشت منتشرشده در صفحۀ نسخه')" :legend="$legends['pub']" />
    </div>
  </section>

  <section id="s4" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('4') }}.</span>{{ __('حرفتان دربارۀ کل نسخه است؟') }}</h2>
    <p class="text-muted leading-8">{{ __('گاهی ایراد در یک نوشته نیست، در خود صفحه است: نسخه‌ای دو بار در فهارس آمده، زیر اثر نادرستی ثبت شده، یا کاتبش در فهارس صفحه‌ای دارد که به این نسخه پیوند نخورده است. این‌ها را با کارت‌های «دربارۀ کل این نسخه» بگویید. اگر پیشنهادتان پذیرفته شود، داوران خود این تغییر را در فهارس انجام می‌دهند.') }}</p>
    <div class="flex flex-wrap gap-2">
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('همین نسخه دو بار آمده') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('از اثر دیگری است') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('کاتبش در فهارس صفحه دارد') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('از روی نسخۀ دیگری نوشته شده') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('به کتابخانۀ دیگری رفته') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('اصلاً نسخه نیست') }}</span>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('1') }}</span>{{ __('کارت مناسب را بزنید') }}</h3>
      <p class="m-0 leading-8 text-ink">{!! __('در پنجرۀ «چه می‌خواهید بگویید؟» (:link)، زیر «دربارۀ کل این نسخه»، کارتی را برگزینید که حرفتان را می‌گوید. زیر عنوان هر کارت نمونه‌ای کوتاه آمده است. چند کارت در خود صفحه هم دکمه دارند؛ مثلاً در کادر «شما هم می‌توانید بیفزایید»، «افزودن مالک، واقف، مصحح…» و «افزودن رابطه».', ['link' => '<a href="#s1" class="text-cinnabar hover:underline">' . e(__('بخش ۱')) . '</a>']) !!}</p>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('2') }}</span>{{ __('فرم کارت را پر کنید') }}</h3>
      <x-guide.figure name="rel" :alt="__('فرم پیشنهاد دربارۀ کاتب نسخه')" :legend="$legends['rel']" />
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('صفحه‌های اثر، شخص، کتابخانه و فهرست هم کارت‌های «دربارۀ کل این …» دارند، هر کدام با گزینه‌های خودش؛ مثلاً در صفحۀ شخص «نام یا شهرت دیگری دارد» و «دوره‌ای از زندگی‌اش»، و در صفحۀ اثر «دربارۀ پدیدآور».') }}</p>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('3') }}</span>{{ __('اگر پذیرفته شود') }}</h3>
      <p class="m-0 leading-8 text-ink">{{ __('داور تغییر را در خود فهارس انجام می‌دهد: دو صفحۀ تکراری یکی می‌شوند، نسخه به صفحۀ اثر درستش می‌رود، کاتب به صفحۀ خودش پیوند می‌خورد، یا رابطۀ دو نسخه ثبت می‌شود. این تغییر در «تاریخچۀ اصلاحات» همان صفحه هم ثبت می‌شود، و اگر خواسته باشید با نام شما.') }}</p>
    </div>
  </section>

  <section id="s5" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('5') }}.</span>{{ __('متن فهرستِ کنار نسخه به آن نمی‌خورد؟') }}</h2>
    <p class="text-muted leading-8">{{ __('در صفحۀ بسیاری از نسخه‌ها، زیر «متن مأخذ»، متنِ همان نسخه از فهرست چاپی کتابخانه آمده است و برگۀ چاپی‌اش را هم می‌توان دید. بخشی از این متن‌ها را هوشواره با تطبیق شمارۀ نسخه پیدا کرده و هنوز کسی آن‌ها را بازبینی نکرده است. اگر متن یا برگه از نسخۀ دیگری است، یا جلد و صفحه‌اش غلط است، به ما بگویید.') }}</p>
    <div class="flex flex-wrap gap-2">
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('متن دربارۀ نسخۀ دیگری است') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('جلد یا صفحۀ فهرست غلط است') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('این نسخه در آن فهرست نیامده') }}</span>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('1') }}</span>{{ __('متن را با برگه بسنجید') }}</h3>
      <x-guide.figure name="src" :alt="__('متن مأخذ یک نسخه، با نشانۀ استخراج خودکار')" :legend="$legends['src']" />
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('2') }}</span>{{ __('نشانی درست را بنویسید') }}</h3>
      <x-guide.figure name="addr" :alt="__('فرم گزارش نشانی نادرست در فهرست')" :legend="$legends['addr']" />
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{!! __('نشانی متن‌هایی که بازبینی شده‌اند هم ممکن است غلط باشد. در کادر «در مآخذ نسخه‌شناسی» کنار هر نشانی مدادی هست که همین فرم را باز می‌کند (:link).', ['link' => '<a href="#s2" class="text-cinnabar hover:underline">' . e(__('بخش ۲')) . '</a>']) !!}</p>
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{!! __('اگر متن از همین نسخه است ولی جایی از آن غلط خوانده شده، آن را در خود متن درست کنید (:link).', ['link' => '<a href="#s6" class="text-cinnabar hover:underline">' . e(__('بخش ۶')) . '</a>']) !!}</p>
    </div>
  </section>

  <section id="s6" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('6') }}.</span>{{ __('متن منبعی غلط خوانده شده؟ همان‌جا درستش کنید') }}</h2>
    <p class="text-muted leading-8">{{ __('متن منبع‌ها را ماشین از روی برگه‌های چاپی خوانده است و جای‌جای آن غلط دارد: حرفی جدا افتاده، عددی جابه‌جا شده یا واژه‌ای بد خوانده شده. این غلط‌ها را در خود متن درست کنید: در صفحۀ متن منبع (در صفحۀ نسخه، دکمۀ «متن در منبع» در کادر «متن مأخذ» آن را باز می‌کند)، و در صفحۀ هر مدخل منبع.') }}</p>
    <div class="flex flex-wrap gap-2">
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('حرف یا واژه‌ای غلط خوانده شده') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('عددی با برگۀ چاپی نمی‌خواند') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('خود چاپ غلط دارد') }}</span>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('1') }}</span>{{ __('تکۀ غلط را برگزینید') }}</h3>
      <x-guide.figure name="pick" :alt="__('تکه‌ای از متن یک صفحۀ منبع، برگزیده، با دکمه‌های زیر آن')" :legend="$legends['pick']" />
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('2') }}</span>{{ __('درستش را بنویسید') }}</h3>
      <x-guide.figure name="fix" :alt="__('جعبۀ اصلاح یک تکه از متن منبع')" :legend="$legends['fix']" />
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('تا داوری نشده، تکه در متن نشانه‌ای دارد. با زدن روی آن، اصلاح خود و وضعش را می‌بینید، و اگر پشیمان شدید «پس گرفتن» را بزنید.') }}</p>
    </div>
  </section>

  <section id="s7" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('7') }}.</span>{{ __('چند دقیقه وقت دارید؟ در تصحیح جمعی شرکت کنید') }}</h2>
    <p class="text-muted leading-8">{{ __('لازم نیست غلطی را خودتان پیدا کنید. بخشی از داده‌های فهارس را ماشین ساخته و هنوز کسی آن را ندیده است. در تصحیح جمعی، سایت شواهد هر مورد را کنار هم می‌گذارد و یک پرسش ساده می‌پرسد. شما می‌بینید و پاسخ می‌دهید، و هر وقت خواستید دست می‌کشید.') }}</p>
    <div class="flex flex-wrap gap-2">
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('نسخه در فهرست چاپی') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('اشخاص هم‌نام') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('یک نام، چند کاتب؟') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('پدیدآور اثر') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('تناقض تاریخ') }}</span>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('1') }}</span>{{ __('یک دسته را برگزینید') }}</h3>
      <x-guide.figure name="queues" :alt="__('دسته‌های تصحیح جمعی در صفحۀ اصلاحات و تعلیقات')" :legend="$legends['queues']" />
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('2') }}</span>{{ __('ببینید و پاسخ دهید') }}</h3>
      <x-guide.figure name="card" :alt="__('یک مورد از دستۀ «نسخه در فهرست چاپی»: نسخه، برگۀ فهرست و پاسخ‌ها')" :legend="$legends['card']" />
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('برای پاسخ دادن باید وارد سایت شوید؛ بی‌ورود هم می‌توانید موردها را ببینید. پس از هر پاسخ، مورد بعدی خودبه‌خود می‌آید. پرسش و پاسخ‌های دسته‌های دیگر فرق دارد، ولی روال همین است.') }}</p>
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('پاسخ شما چیزی را در داده‌ها تغییر نمی‌دهد: کنار پاسخ دیگران به داوران می‌رسد و تصمیم با آنان است. اگر پذیرفته شد و گزینۀ پایین کارت را زده باشید، نامتان در «اصلاحات و تعلیقات» می‌آید. پاسخ خود به هر مورد را هم هر وقت خواستید می‌توانید عوض کنید.') }}</p>
    </div>
  </section>

  <section id="s8" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('8') }}.</span>{{ __('حرف دیگری دارید؟ با ما در میان بگذارید') }}</h2>
    <p class="text-muted leading-8">{!! __('هرچه دربارۀ یک نسخه، اثر، شخص، کتابخانه یا منبع است، با «مشارکت در این صفحه» در صفحۀ همان رکورد دقیق‌تر به دست داوران می‌رسد (:link). ولی اگر چیزی در خود سایت کار نمی‌کند، پیشنهادی برای سایت دارید، یا می‌خواهید با گروه فهارس همکاری کنید، از این دو راه بگویید.', ['link' => '<a href="#s1" class="text-cinnabar hover:underline">' . e(__('بخش ۱')) . '</a>']) !!}</p>
    <div class="flex flex-wrap gap-2">
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('چیزی کار نمی‌کند') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('پیشنهادی برای سایت') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('آمار یا نمودار تازه') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('پرسش یا همکاری') }}</span>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('1') }}</span>{{ __('پیوندها پایین هر صفحه است') }}</h3>
      <x-guide.figure name="footer" :alt="__('پیوندهای گزارش اشکال و تماس با ما در پایین صفحه')" :legend="$legends['footer']" />
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('2') }}</span>{{ __('گزارش اشکال یا پیشنهاد') }}</h3>
      <x-guide.figure name="feedback" :alt="__('پنجرۀ گزارش اشکال یا پیشنهاد')" :legend="$legends['feedback']" />
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('3') }}</span>{{ __('تماس با ما') }}</h3>
      <x-guide.figure name="contact" :alt="__('صفحۀ تماس با ما')" :legend="$legends['contact']" />
    </div>
  </section>

  <section id="s9" class="scroll-mt-24 space-y-4">
    <h2 class="font-naskh text-xl sm:text-2xl font-bold text-ink leading-relaxed"><span class="text-cinnabar ms-0 me-1.5">{{ Num::digits('9') }}.</span>{{ __('پیشنهاد شما پس از فرستادن کجا می‌رود؟') }}</h2>
    <p class="text-muted leading-8">{{ __('هرچه می‌فرستید، از اصلاح یک فیلد تا یادداشت و پاسخ تصحیح جمعی، نخست به داوران فهارس می‌رسد و تا آنان نپذیرند، در صفحه چیزی عوض نمی‌شود. داوران پیشنهاد را با منبعی که گفته‌اید می‌سنجند. اگر چیزی ناروشن باشد، از شما می‌پرسند.') }}</p>
    <div class="flex flex-wrap gap-2">
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('در انتظار داوری') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('منتظر پاسخ شما') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('مقدار منتخب') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('قول دیگر') }}</span>
        <span class="px-3 py-1 rounded-full bg-surface border border-line text-xs sm:text-sm text-ink">{{ __('رد شد') }}</span>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('1') }}</span>{{ __('پیشنهادهای خود را دنبال کنید') }}</h3>
      <x-guide.figure name="my" :alt="__('صفحۀ پیشنهادهای من، با سه پیشنهاد نمونه')" :legend="$legends['my']" />
      <p class="m-0 p-3 border-s-4 border-gold bg-paper rounded-sm text-sm leading-7 text-ink">{{ __('پیشنهادهای این تصویر نمونه‌اند و برای این راهنما ساخته شده‌اند.') }}</p>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('2') }}</span>{{ __('خبرش به شما می‌رسد') }}</h3>
      <ul class="list-disc ps-5 space-y-2 leading-8 text-ink">
        <li>{{ __('وقتی پیشنهادی داوری شد، به شما خبر می‌دهیم. اعلان‌ها را در منوی حساب، در «اعلان‌ها» می‌بینید، و در «تنظیمات اعلان» برمی‌گزینید که از چه راهی برسند: ایمیل، فهرست اعلان‌های سایت یا تلگرام.') }}</li>
        <li>{{ __('اگر داوری پرسشی داشته باشد، پیشنهاد «منتظر پاسخ شما» می‌شود. پرسش را در «پیام‌ها» در منوی حساب می‌بینید و همان‌جا پاسخ می‌دهید.') }}</li>
        <li>{{ __('اگر بی‌ورود پیشنهاد فرستاده‌اید و خواسته‌اید خبرتان کنیم، خبر داوری به ایمیلی می‌رسد که نوشته‌اید.') }}</li>
      </ul>
    </div>

    <div class="p-4 sm:p-5 bg-surface border border-line rounded-sm space-y-4">
      <h3 class="flex items-center gap-2 font-bold text-ink"><span class="inline-flex items-center justify-center w-7 h-7 rounded-full bg-ink text-surface text-sm">{{ Num::digits('3') }}</span>{{ __('نام شما کنار کارتان می‌ماند') }}</h3>
      <ul class="list-disc ps-5 space-y-2 leading-8 text-ink">
        <li>{!! __('اگر خواسته‌اید نامتان بیاید، هر پیشنهاد پذیرفته‌شده با نام شما در «اصلاحات و تعلیقات» ثبت می‌شود و در «با سپاس از» شمار کارهای شما دیده می‌شود (:link).', ['link' => '<a href="#s7" class="text-cinnabar hover:underline">' . e(__('بخش ۷')) . '</a>']) !!}</li>
        <li>{!! __('یادداشت پذیرفته‌شده در صفحۀ همان رکورد، با نام شما و تاریخ پذیرش، منتشر می‌شود (:link).', ['link' => '<a href="#s3" class="text-cinnabar hover:underline">' . e(__('بخش ۳')) . '</a>']) !!}</li>
        <li>{{ __('اگر نخواسته‌اید نامتان بیاید، کارتان بی‌نام، با عنوان «یک پژوهشگر»، ثبت می‌شود.') }}</li>
      </ul>
    </div>
  </section>

</article>
@endsection
