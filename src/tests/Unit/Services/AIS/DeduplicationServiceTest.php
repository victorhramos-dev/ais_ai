<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AIS;

use App\Services\AIS\DeduplicationService;
use App\Services\AIS\DeduplicationServiceInterface;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class DeduplicationServiceTest extends TestCase
{
    private DeduplicationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new DeduplicationService;

        Redis::del('ais:dedup:stats');
    }

    protected function tearDown(): void
    {
        Redis::del('ais:dedup:stats');
        parent::tearDown();
    }

    /** @test */
    public function it_implements_deduplication_service_interface(): void
    {
        $this->assertInstanceOf(DeduplicationServiceInterface::class, $this->service);
    }

    /** @test */
    public function it_generates_32_character_hash(): void
    {
        $message = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44';

        $hash = $this->service->generateHash($message);

        $this->assertEquals(32, strlen($hash));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $hash);
    }

    /** @test */
    public function it_generates_deterministic_hash_for_same_message(): void
    {
        $message = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44';

        $hash1 = $this->service->generateHash($message);
        $hash2 = $this->service->generateHash($message);

        $this->assertEquals($hash1, $hash2);
    }

    /** @test */
    public function it_generates_same_hash_regardless_of_case(): void
    {
        $messageUpper = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44';
        $messageLower = '!aivdm,1,1,,a,13hoi:0p00`sstvfnfbegh6l088h,0*44';

        $hash1 = $this->service->generateHash($messageUpper);
        $hash2 = $this->service->generateHash($messageLower);

        $this->assertEquals($hash1, $hash2);
    }

    /** @test */
    public function it_removes_tag_block_before_hashing(): void
    {
        $withTag = '\s:2573135,c:1671620143*0B\!AIVDM,1,1,,A,16:=?;0P00,0*44';
        $withoutTag = '!AIVDM,1,1,,A,16:=?;0P00,0*44';

        $hash1 = $this->service->generateHash($withTag);
        $hash2 = $this->service->generateHash($withoutTag);

        $this->assertEquals($hash1, $hash2);
    }

    /** @test */
    public function it_handles_tag_block_with_dollar_sign_sentence(): void
    {
        $withTag = '\s:123,c:456*0B\$GPGGA,123519,4807.038,N,01131.000,E,1,08,0.9,545.4,M,47.0,M,,*47';
        $withoutTag = '$GPGGA,123519,4807.038,N,01131.000,E,1,08,0.9,545.4,M,47.0,M,,*47';

        $hash1 = $this->service->generateHash($withTag);
        $hash2 = $this->service->generateHash($withoutTag);

        $this->assertEquals($hash1, $hash2);
    }

    /** @test */
    public function it_generates_different_hashes_for_different_messages(): void
    {
        $message1 = '!AIVDM,1,1,,A,13HOI:0P00`SstvFnFbeGH6L088h,0*44';
        $message2 = '!AIVDM,1,1,,B,15M67FC000G?q7fK>g:o7@1:0L3S,0*5C';

        $hash1 = $this->service->generateHash($message1);
        $hash2 = $this->service->generateHash($message2);

        $this->assertNotEquals($hash1, $hash2);
    }

    /** @test */
    public function it_trims_whitespace_before_hashing(): void
    {
        $messageClean = '!AIVDM,1,1,,A,13HOI:0P00,0*44';
        $messageWhitespace = "  !AIVDM,1,1,,A,13HOI:0P00,0*44  \n";

        $hash1 = $this->service->generateHash($messageClean);
        $hash2 = $this->service->generateHash($messageWhitespace);

        $this->assertEquals($hash1, $hash2);
    }

    /** @test */
    public function it_returns_false_for_first_occurrence(): void
    {
        $hash = 'test_first_' . uniqid();

        $isDuplicate = $this->service->isDuplicate($hash);

        $this->assertFalse($isDuplicate);

        Redis::del('ais:dedup:' . $hash);
    }

    /** @test */
    public function it_returns_true_for_duplicate(): void
    {
        $hash = 'test_dup_' . uniqid();

        $this->service->isDuplicate($hash);
        $isDuplicate = $this->service->isDuplicate($hash);

        $this->assertTrue($isDuplicate);

        Redis::del('ais:dedup:' . $hash);
    }

    /** @test */
    public function it_tracks_checked_count_in_stats(): void
    {
        $hash = 'test_stats_' . uniqid();

        $this->service->isDuplicate($hash);
        $stats = $this->service->getStats();

        $this->assertGreaterThanOrEqual(1, $stats['checked']);

        Redis::del('ais:dedup:' . $hash);
    }

    /** @test */
    public function it_tracks_duplicate_count_in_stats(): void
    {
        $hash = 'test_dup_stats_' . uniqid();

        $this->service->isDuplicate($hash);
        $this->service->isDuplicate($hash);

        $stats = $this->service->getStats();

        $this->assertGreaterThanOrEqual(1, $stats['duplicates_layer1']);

        Redis::del('ais:dedup:' . $hash);
    }

    /** @test */
    public function get_stats_returns_expected_structure(): void
    {
        $stats = $this->service->getStats();

        $this->assertArrayHasKey('checked', $stats);
        $this->assertArrayHasKey('duplicates_layer1', $stats);
        $this->assertArrayHasKey('bloom_probable_dups', $stats);
        $this->assertArrayHasKey('bloom_capacity', $stats);
        $this->assertArrayHasKey('bloom_size', $stats);
    }
}
