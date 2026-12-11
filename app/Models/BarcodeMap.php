<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BarcodeMap extends Model
{
    protected $table = 'barcode_chrt_map';

    protected $primaryKey = 'barcode';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];
}
