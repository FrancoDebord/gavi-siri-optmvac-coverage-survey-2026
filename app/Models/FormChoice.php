<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FormChoice extends Model
{
    public $timestamps = false;

    protected $fillable = ['form_version_id', 'list_name', 'name', 'label', 'labels', 'extra'];

    protected function casts(): array
    {
        // labels : libellé dans chaque langue du formulaire (« english (en) » => …), null si une seule langue.
        return ['extra' => 'array', 'labels' => 'array'];
    }
}
