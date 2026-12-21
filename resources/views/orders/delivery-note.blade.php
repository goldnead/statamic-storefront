@extends('statamic-storefront::orders.layout')

@section('title', __('storefront::orders.delivery_note').' #'.$order->id)

@section('content')
    <strong>{{ config('storefront.shop_name') ?: config('app.name') }}</strong>
    <address>{{ $address }}</address>
    <h1>@yield('title')</h1>
    <p>{{ __('storefront::orders.order_date') }}: {{ $order->created_at->locale(app()->getLocale())->isoFormat('L') }}</p>
    <table>
        <thead>
            <tr>
                <th>{{ __('storefront::orders.sku') }}</th>
                <th>{{ __('storefront::orders.product') }}</th>
                <th class="number">{{ __('storefront::orders.quantity') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                <tr>
                    <td>{{ $item->product }}</td>
                    <td>{{ $item->name }}</td>
                    <td class="number">{{ $item->quantity }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endsection
