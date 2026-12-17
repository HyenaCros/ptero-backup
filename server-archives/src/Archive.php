<?php

namespace ServerArchives;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class Archive extends Model
{
    protected $table = 'ext_server_archives_archives';

    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['protected' => 'boolean', 'expires_at' => 'datetime'];

    public function indexManifest(array $manifest): void
    {
        DB::transaction(function () use ($manifest) {
            foreach ($manifest['artifacts'] as $type => $details) {
                DB::table('ext_server_archives_artifacts')->updateOrInsert(
                    ['archive' => $this->uuid, 'type' => $type], ['details' => json_encode($details, JSON_THROW_ON_ERROR)]
                );
            }
            $this->update(['status' => 'complete', 'bytes' => array_sum(array_column($manifest['artifacts'], 'size'))]);
        });
    }
}
