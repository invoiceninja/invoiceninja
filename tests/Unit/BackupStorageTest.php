<?php

namespace Tests\Unit;

use App\Models\Backup;
use App\Models\Client;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Mockery;
use Tests\TestCase;

class BackupStorageTest extends TestCase
{
    public function testHostedBackupsUseLocalTestStorage(): void
    {
        config(['ninja.environment' => 'hosted']);
        $disk = Storage::disk('backup');
        $this->assertInstanceOf(LocalFilesystemAdapter::class, $disk->getAdapter());

        $client = Mockery::mock(Client::class);
        $client->shouldReceive('backup_path')->once()->andReturn('client/backups');
        $backup = Mockery::mock(Backup::class)->makePartial();
        $backup->shouldReceive('save')->once()->andReturnTrue();

        $backup->storeRemotely('<p>Invoice</p>', $client);

        $this->assertSame('backup', $backup->disk);
        $this->assertSame('<p>Invoice</p>', $disk->get($backup->filename));
    }
}
