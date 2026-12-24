
<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
<style>
    .notification-body h1 {
        text-align: center;
        margin: 0 0 20px;
        line-height: 1.5;
    }

    .notification-body p {
        text-align: center;
        margin: 0 0 14px;
        line-height: 1.7;
    }

    .notification-body .action {
        margin: 24px auto;
    }
</style>

<div class="notification-body" style="text-align: center;">
{!! \Illuminate\Mail\Markdown::parse($slot) !!}
</div>

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} Finance Insight. 모든 권리 보유.
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
