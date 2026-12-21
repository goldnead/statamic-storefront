<?php

namespace Goldnead\StatamicStorefront\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $return_id
 * @property int $payment_item_id
 * @property string $sku
 * @property int $quantity
 * @property int|null $restocked_quantity
 * @property bool $resellable
 */
class ShopReturnLine extends Model
{
    protected $guarded = [];

    protected $casts = ['resellable' => 'boolean', 'quantity' => 'integer', 'restocked_quantity' => 'integer'];
}
