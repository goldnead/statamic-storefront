<p>{{ $confirmUrl ? __('storefront::alerts.request', ['product' => $productName]) : __('storefront::alerts.available', ['product' => $productName]) }}</p>
@if ($confirmUrl)
    <p><a href="{{ $confirmUrl }}">{{ __('storefront::alerts.confirm') }}</a></p>
    <p>{{ __('storefront::alerts.privacy') }}</p>
@elseif ($pageUrl)
    <p><a href="{{ $pageUrl }}">{{ __('storefront::alerts.view') }}</a></p>
@endif
<p><a href="{{ $unsubscribeUrl }}">{{ __('storefront::alerts.unsubscribe') }}</a></p>
