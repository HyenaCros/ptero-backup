<?php

namespace ServerArchives;

use Illuminate\Database\Eloquent\Model;

final class Operation extends Model
{
    protected $table = 'ext_server_archives_operations';

    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $hidden = ['options', 'backup', 'actor'];

    protected $casts = ['options' => 'encrypted:array', 'restart' => 'boolean'];

    public function stage(string $stage, array $fields = []): void
    {
        $this->update(['stage' => $stage] + $fields);
    }
}
