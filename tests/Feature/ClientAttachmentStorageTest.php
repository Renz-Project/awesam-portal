<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\ClientController;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RealRashid\SweetAlert\Facades\Alert;
use Tests\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ClientAttachmentStorageTest extends TestCase
{
    private $publicDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publicDirectory = sys_get_temp_dir() . '/client-uploads-' . uniqid();
        $this->app->instance('path.public', $this->publicDirectory);
    }

    protected function tearDown(): void
    {
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->publicDirectory);
        parent::tearDown();
    }

    /** @dataProvider uploadResults */
    public function test_upload_uses_public_storage_only_when_s3_fails($result)
    {
        $attachment = Mockery::mock('overload:App\ClientAttachment');
        $attachment->shouldReceive('save')->once()->andReturn(true);

        $s3 = Mockery::mock();
        $expectation = $s3->shouldReceive('put')->once()->with('client-attachments', Mockery::type(UploadedFile::class));
        if ($result === 'exception') {
            $expectation->andThrow(new \RuntimeException('S3 unavailable'));
        } else {
            $expectation->andReturn($result);
        }
        Storage::shouldReceive('disk')->with('s3')->once()->andReturn($s3);

        if ($result !== 'client-attachments/s3.pdf') {
            Log::shouldReceive('warning')->once();
        }

        Alert::shouldReceive('success')->once()->andReturnSelf();
        Alert::shouldReceive('persistent')->once();

        $request = Request::create('/upload/1', 'POST', [], [], [
            'file' => UploadedFile::fake()->create('document.pdf', 1),
        ]);

        $response = (new ClientController)->upload($request, 1);
        $this->assertEquals(302, $response->getStatusCode());
        $files = glob($this->publicDirectory . '/uploads/client-attachments/*') ?: [];
        $this->assertCount($result === 'client-attachments/s3.pdf' ? 0 : 1, $files);
    }

    public function uploadResults()
    {
        return [['exception'], [false], ['client-attachments/s3.pdf']];
    }

    public function test_failed_public_write_does_not_save_an_attachment()
    {
        $attachment = Mockery::mock('overload:App\ClientAttachment');
        $attachment->shouldNotReceive('save');
        $disk = Mockery::mock();
        $disk->shouldReceive('put')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('s3')->once()->andReturn($disk);
        Log::shouldReceive('warning')->once();

        mkdir($this->publicDirectory, 0777, true);
        file_put_contents($this->publicDirectory . '/uploads', 'Blocks directory creation');

        $request = Request::create('/upload/1', 'POST', [], [], [
            'file' => UploadedFile::fake()->create('document.pdf', 1),
        ]);

        try {
            (new ClientController)->upload($request, 1);
            $this->fail('The upload should fail when neither disk stores the file.');
        } catch (\Symfony\Component\HttpFoundation\File\Exception\FileException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
    }

    public function test_public_attachment_is_served_without_contacting_s3()
    {
        $attachment = Mockery::mock('alias:App\ClientAttachment');
        $attachment->shouldReceive('findOrFail')->with(1)->andReturn((object) [
            'file' => 'uploads/client-attachments/local.pdf',
        ]);
        mkdir(public_path('uploads/client-attachments'), 0777, true);
        file_put_contents(public_path('uploads/client-attachments/local.pdf'), 'document');
        Storage::shouldReceive('disk')->never();

        $response = (new ClientController)->viewAttachment(new Request, 1);
        $this->assertEquals(url('uploads/client-attachments/local.pdf'), $response->getTargetUrl());
    }

    public function test_aws_view_failure_returns_a_readable_unavailable_message()
    {
        $attachment = Mockery::mock('alias:App\ClientAttachment');
        $attachment->shouldReceive('findOrFail')->with(1)->andReturn((object) [
            'file' => 'client-attachments/remote.pdf',
            'document_name' => 'Treatment <plan>.pdf',
            'client_id' => 12,
            'id' => 1,
        ]);
        $s3 = Mockery::mock();
        $s3->shouldReceive('getDriver->getAdapter->getMetadata')->once()->andThrow(new \RuntimeException('InvalidAccessKeyId'));
        Storage::shouldReceive('disk')->with('s3')->once()->andReturn($s3);
        Log::shouldReceive('warning')->once();

        $response = (new ClientController)->viewAttachment(new Request, 1);
        $this->assertEquals(503, $response->getStatusCode());
        $this->assertStringContainsString('AWS storage is currently unavailable', $response->getContent());
        $this->assertStringContainsString('Treatment &lt;plan&gt;.pdf', $response->getContent());
        $this->assertStringContainsString(url('client/12'), $response->getContent());
        $this->assertStringContainsString(url('view-attachment/1'), $response->getContent());
    }

    public function test_older_s3_record_uses_a_local_copy_first()
    {
        $attachment = Mockery::mock('alias:App\ClientAttachment');
        $attachment->shouldReceive('findOrFail')->with(1)->andReturn((object) [
            'file' => 'client-attachments/local.pdf',
        ]);
        mkdir(public_path('uploads/client-attachments'), 0777, true);
        file_put_contents(public_path('uploads/client-attachments/local.pdf'), 'document');
        Storage::shouldReceive('disk')->never();

        $response = (new ClientController)->viewAttachment(new Request, 1);
        $this->assertEquals(url('uploads/client-attachments/local.pdf'), $response->getTargetUrl());
    }

    public function test_missing_s3_file_uses_the_styled_404_page()
    {
        $attachment = Mockery::mock('alias:App\ClientAttachment');
        $attachment->shouldReceive('findOrFail')->with(1)->andReturn((object) [
            'file' => 'client-attachments/missing.pdf',
            'document_name' => 'Missing.pdf',
            'client_id' => 12,
            'id' => 1,
        ]);
        $s3 = Mockery::mock();
        $s3->shouldReceive('getDriver->getAdapter->getMetadata')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('s3')->once()->andReturn($s3);

        $response = (new ClientController)->viewAttachment(new Request, 1);
        $this->assertEquals(404, $response->getStatusCode());
        $this->assertStringContainsString('Document not found', $response->getContent());
        $this->assertStringNotContainsString('AWS storage is currently unavailable', $response->getContent());
    }

    /** @dataProvider legacyAttachmentPaths */
    public function test_stored_filename_is_checked_in_public_attachments_before_aws($storedPath)
    {
        $attachment = Mockery::mock('alias:App\ClientAttachment');
        $attachment->shouldReceive('findOrFail')->with(1)->andReturn((object) [
            'file' => $storedPath,
        ]);
        mkdir(public_path('attachments'), 0777, true);
        file_put_contents(public_path('attachments/123_treatment plan.pdf'), 'document');
        Storage::shouldReceive('disk')->never();

        $response = (new ClientController)->viewAttachment(new Request, 1);
        $this->assertEquals(url('attachments/123_treatment plan.pdf'), $response->getTargetUrl());
    }

    public function legacyAttachmentPaths()
    {
        return [
            ['/attachments/123_treatment plan.pdf'],
            ['attachments/123_treatment plan.pdf'],
            ['client-attachments/123_treatment plan.pdf'],
            ['123_treatment plan.pdf'],
        ];
    }
}
