<form method="post" action="{{ route('statamic.storefront.stock-alert') }}">
    @csrf
    <input type="hidden" name="site" value="{{ $site }}">
    @if ($variants)
        <label>{{ __('storefront::messages.variant') }}
            <select name="handle" required>
                @foreach ($variants as $variant)
                    <option value="{{ $variant['sku'] }}">{{ $variant['label'] }}</option>
                @endforeach
            </select>
        </label>
    @else
        <input type="hidden" name="handle" value="{{ $handle }}">
    @endif
    <input hidden name="website" tabindex="-1" autocomplete="off">
    <label>{{ __('storefront::alerts.email') }}
        <input type="email" name="email" maxlength="255" autocomplete="email" required>
    </label>
    <p>{{ __('storefront::alerts.privacy') }}</p>
    <button type="submit">{{ __('storefront::alerts.submit') }}</button>
</form>
