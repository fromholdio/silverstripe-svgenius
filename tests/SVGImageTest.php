<?php

namespace Fromholdio\SVGenius\Tests;

use Dom\HTMLDocument;
use Fromholdio\SVGenius\Model\SVGImage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Upload;
use SilverStripe\Assets\Upload_Validator;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;

class SVGImageTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('SVGImageTest');
        Upload_Validator::config()->set('use_is_uploaded_file', false);
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    public function testUploadAndPublishStoreOnlySanitisedSVG(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents(
            $path,
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48" onload="alert(1)"><script>alert(1)</script><circle cx="24" cy="24" r="20"/></svg>'
        );
        $tmpFile = [
            'name' => 'icon.svg',
            'tmp_name' => $path,
            'size' => filesize($path),
            'error' => UPLOAD_ERR_OK,
        ];

        $image = SVGImage::create();
        try {
            $this->assertTrue(Upload::create()->loadIntoFile($tmpFile, $image));
        } finally {
            unlink($path);
        }
        $image->publishSingle();

        $storedFiles = $this->getStoredSVGs();
        $this->assertCount(1, $storedFiles);
        $this->assertSame($image->getString(), $storedFiles[0]);
        $this->assertStringContainsString('<circle', $storedFiles[0]);
        $this->assertStringNotContainsString('script', $storedFiles[0]);
        $this->assertStringNotContainsString('onload', $storedFiles[0]);
    }

    public function testUnreadableSVGIsRefusedAndNotStored(): void
    {
        $image = SVGImage::create();
        try {
            $image->setFromString('<svg xmlns="http://www.w3.org/2000/svg"><circle', 'broken.svg');
            $this->fail('An unreadable SVG was accepted');
        } catch (ValidationException $exception) {
            $this->assertSame([], $this->getStoredSVGs());
        }
    }

    public function testInlineOutputKeepsStyleTextInert(): void
    {
        if (!class_exists(HTMLDocument::class)) {
            $this->markTestSkipped('Needs the HTML parser added in PHP 8.4.');
        }

        $image = SVGImage::create();
        $image->setFromString(
            '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="20"><style>/* ]]&gt; &lt;/style&gt;&lt;foo/&gt; */ .a &gt; path[d] { fill: red; }</style><g class="a"><path d="M0 0h10"/></g></svg>',
            'icon.svg'
        );
        $image->write();
        $image->publishSingle();

        $image = SVGImage::get()->byID($image->ID)->ScaleWidth(28);
        $inline = $image->obj('Inline')->forTemplate();
        $html = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $inline . '</body>', LIBXML_NOERROR);

        $this->assertSame($image->getInline(), $inline);
        $this->assertSame(0, $html->querySelectorAll('foo')->length);
        $this->assertSame(
            '/* ]]> </style><foo/> */ .a > path[d] { fill: red; }',
            $html->querySelector('svg style')->textContent
        );
        $this->assertSame('28', $html->querySelector('svg')->getAttribute('width'));
        $this->assertSame('56', $html->querySelector('svg')->getAttribute('height'));
    }

    protected function getStoredSVGs(): array
    {
        $storedFiles = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(TestAssetStore::base_path(), RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'svg') {
                $storedFiles[] = file_get_contents($file->getPathname());
            }
        }
        return $storedFiles;
    }
}
