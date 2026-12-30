@component('mail::message')
@if($shown !== [])
<h1>{{ $title }}</h1>
@endif

@if($intro !== null)
<p>{{ $intro }}</p>
@endif

@if($shown !== [])
<ul>
@foreach($shown as $item)
<li>{{ $item->title }}<br><small>{{ $item->detail }}</small></li>
@endforeach
</ul>
@endif

@if($more !== null)
<p>{{ $more }}</p>
@endif

@component('mail::button', ['url' => $pageUrl])
{{ __('profitability.reminders.mail.button') }}
@endcomponent

{{ __('profitability.reminders.mail.choose') }} [{{ $profileUrl }}]({{ $profileUrl }})
@endcomponent
