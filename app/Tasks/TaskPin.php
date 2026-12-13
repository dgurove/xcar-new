<?php

namespace App\Tasks;

use App\Support\FastAttributes;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** «И следующие по этой машине» (`PassTask`): машина за людьми до конца своей сделки — с другой сделкой закрепление не действует. */
#[Fillable(['offer_id', 'deal_id', 'user_ids', 'author_id'])]
final class TaskPin extends Model
{
    use FastAttributes;

    protected $primaryKey = 'offer_id';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['user_ids' => 'array'];
    }
}
