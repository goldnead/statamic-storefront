@extends('statamic-storefront::orders.layout')

@section('title', __('storefront::orders.packing_list'))

@section('actions')
    @if ($orders->contains('status', 'paid'))
        <form method="post" action="{{ cp_route('utilities.orders.packing-list.pack') }}">
            @csrf
            @foreach ($orders as $order)
                <input type="hidden" name="ids[]" value="{{ $order->id }}">
            @endforeach
            <button type="submit">{{ __('storefront::orders.pack_all') }}</button>
        </form>
    @endif
@endsection

@section('content')
    <h1>@yield('title')</h1>
    @if (session('packed_message'))
        <p role="status">{{ session('packed_message') }}</p>
    @endif
    @if ($orders->isEmpty())
        <p>{{ __('storefront::orders.empty') }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>{{ __('storefront::orders.sku') }}</th>
                    <th>{{ __('storefront::orders.product') }}</th>
                    <th class="number">{{ __('storefront::orders.total_quantity') }}</th>
                    <th class="number">{{ __('storefront::orders.title') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $sku => $row)
                    <tr>
                        <td>{{ $sku }}</td>
                        <td>{{ $row['name'] }}</td>
                        <td class="number">{{ $row['quantity'] }}</td>
                        <td class="number">{{ count($row['orders']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <h2>{{ __('storefront::orders.title') }}</h2>
        <table>
            <thead>
                <tr>
                    <th>{{ __('storefront::orders.order') }}</th>
                    <th>{{ __('storefront::orders.buyer') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($orders as $order)
                    <tr>
                        <td>#{{ $order->id }}</td>
                        <td>{{ $order->payment->name ?: $order->payment->email }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection
