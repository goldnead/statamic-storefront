<h1>{{ __('storefront::messages.checkout.subject') }}</h1>
<p>{!! nl2br(e($items)) !!}</p>
<p>{!! nl2br(e($address)) !!}</p>
<p><strong>{{ __('storefront::messages.checkout.total') }} {{ $total }}</strong></p>
