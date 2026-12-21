<h1>{{ __('storefront::orders.subject') }}</h1>
<p>{!! nl2br(e($items)) !!}</p>
@if ($carrier !== '')
    <p>{{ __('storefront::orders.carrier') }}: {{ $carrier }}</p>
@endif
@if ($tracking_number !== '')
    <p>{{ __('storefront::orders.tracking_number') }}: {{ $tracking_number }}</p>
@endif
@if ($tracking_url !== '')
    <p><a href="{{ $tracking_url }}">{{ __('storefront::orders.track') }}</a></p>
@endif
