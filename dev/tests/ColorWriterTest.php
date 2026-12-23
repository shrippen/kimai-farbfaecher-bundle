<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Tests;

use App\Entity\Customer;
use App\Entity\CustomerMeta;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use KimaiPlugin\FarbfaecherBundle\Model\RestoreEffect;
use KimaiPlugin\FarbfaecherBundle\Service\ColorWriter;
use KimaiPlugin\FarbfaecherBundle\Service\GraphBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Writes into Kimai's real database; every test is rolled back.
 */
final class ColorWriterTest extends TestCase
{
    private Kernel $kernel;
    private EntityManagerInterface $entityManager;
    private string $dataDirectory;
    private ColorWriter $writer;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('prod', false);
        $this->kernel->boot();
        $this->entityManager = $this->kernel->getContainer()->get('doctrine')->getManager();
        $connection = $this->entityManager->getConnection();
        $connection->setNestTransactionsWithSavepoints(true);
        $connection->beginTransaction();

        $this->dataDirectory = sys_get_temp_dir() . '/farbfaecher-' . bin2hex(random_bytes(4));
        mkdir($this->dataDirectory);
        $this->writer = new ColorWriter($this->entityManager, $this->dataDirectory);
    }

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->rollBack();
        $this->kernel->shutdown();
        (new Filesystem())->remove($this->dataDirectory);
        restore_exception_handler();
    }

    public function testApplyWritesAndBacksUp(): void
    {
        $id = $this->createCustomer('#0000ff');

        $result = $this->writer->apply(['customer:' . $id => '#ABC', 'customer:999999' => '#123456'], 'Label', 'anna');

        self::assertSame(1, $result->count);
        self::assertSame('#aabbcc', $this->storedColor($id));
        $backups = $this->history();
        self::assertCount(1, $backups);
        self::assertSame([$result->backupId, 'anna', 'Label', 1], [$backups[0]['id'], $backups[0]['user'], $backups[0]['label'], $backups[0]['count']]);
    }

    public function testSameColorIsNoChange(): void
    {
        $id = $this->createCustomer('#0000ff');

        $result = $this->writer->apply(['customer:' . $id => '#0000ff'], 'Label', 'anna');

        self::assertSame([0, null], [$result->count, $result->backupId]);
        self::assertSame([], $this->history());
    }

    public function testRestoreAndRestoreAgain(): void
    {
        $colored = $this->createCustomer('#0000ff');
        $empty = $this->createCustomer(null);
        $applied = $this->writer->apply(['customer:' . $colored => '#ff0000', 'customer:' . $empty => '#00ff00'], 'Label', 'anna');

        $undone = $this->writer->restore((string) $applied->backupId, 'Undo', 'anna');

        self::assertSame([2, 0], [$undone->count, $undone->skipped]);
        self::assertSame('#0000ff', $this->storedColor($colored));
        self::assertNull($this->storedColor($empty));

        // the undo is a batch like any other
        $this->writer->restore((string) $undone->backupId, 'Redo', 'anna');
        self::assertSame('#ff0000', $this->storedColor($colored));
        self::assertSame('#00ff00', $this->storedColor($empty));
    }

    public function testRestoreSkipsWhatChangedSince(): void
    {
        $id = $this->createCustomer('#0000ff');
        $applied = $this->writer->apply(['customer:' . $id => '#ff0000'], 'Label', 'anna');
        $this->writer->apply(['customer:' . $id => '#00ff00'], 'Later', 'ben');

        $result = $this->writer->restore((string) $applied->backupId, 'Restore', 'anna');

        self::assertSame([0, 1], [$result->count, $result->skipped]);
        self::assertSame('#00ff00', $this->storedColor($id));
    }

    /**
     * Without a backup there is no undo, so nothing may be written.
     */
    #[DataProvider('brokenFolders')]
    public function testNoBackupNoChange(\Closure $break): void
    {
        $id = $this->createCustomer('#0000ff');
        $break($this->dataDirectory . '/farbfaecher');

        $failed = false;
        try {
            $this->writer->apply(['customer:' . $id => '#ff0000'], 'Label', 'anna');
        } catch (\RuntimeException) {
            $failed = true;
        }

        self::assertSame('#0000ff', $this->storedColor($id));
        self::assertTrue($failed, 'the failure must not pass unnoticed');
    }

    /**
     * @return iterable<string, array{0: \Closure(string): void}>
     */
    public static function brokenFolders(): iterable
    {
        yield 'cannot be created' => [static function (string $dir): void { touch($dir); }];
        // /proc takes no files, not even from root (chmod would not stop root)
        yield 'not writable' => [static function (string $dir): void { symlink('/proc/self', $dir); }];
    }

    /**
     * Locked between preview and "apply".
     */
    public function testApplyLeavesLockedColor(): void
    {
        $locked = $this->createCustomer('#0000ff');
        $free = $this->createCustomer('#0000ff');
        $this->lock($locked);

        $result = $this->writer->apply(['customer:' . $locked => '#ff0000', 'customer:' . $free => '#ff0000'], 'Label', 'anna');

        self::assertSame('#0000ff', $this->storedColor($locked));
        self::assertSame('#ff0000', $this->storedColor($free));
        self::assertSame([1, 1], [$result->count, $result->locked]);
    }

    /**
     * Locked after the backup.
     */
    public function testRestoreLeavesLockedColor(): void
    {
        $id = $this->createCustomer('#0000ff');
        $applied = $this->writer->apply(['customer:' . $id => '#ff0000'], 'Label', 'anna');
        $this->lock($id);

        $result = $this->writer->restore((string) $applied->backupId, 'Restore', 'anna');

        self::assertSame('#ff0000', $this->storedColor($id));
        self::assertSame([0, 0, 1], [$result->count, $result->skipped, $result->locked]);
    }

    public function testBackupIdCannotLeaveTheFolder(): void
    {
        mkdir($this->dataDirectory . '/farbfaecher');
        file_put_contents($this->dataDirectory . '/secret.json', '{"changes": []}');

        self::assertFalse($this->writer->hasBackup('../secret'));
    }

    /**
     * @param \Closure(self, int): void $later what happens after the batch
     */
    #[DataProvider('laterStates')]
    public function testPreviewSaysWhatRestoreDoes(\Closure $later, RestoreEffect $effect, array $counts): void
    {
        $id = $this->createCustomer('#0000ff');
        $applied = $this->writer->apply(['customer:' . $id => '#ff0000'], 'Label', 'anna');
        $later($this, $id);

        $preview = $this->writer->preview((string) $applied->backupId);

        self::assertNotNull($preview);
        self::assertSame(['Label', 'anna'], [$preview->label, $preview->user]);
        $entry = $preview->entries[0];
        self::assertSame(['customer', '#0000ff', '#ff0000', $effect], [$entry->getType(), $entry->old, $entry->new, $entry->effect]);
        self::assertSame($effect === RestoreEffect::Reset, $preview->canRestore());

        $result = $this->writer->restore((string) $applied->backupId, 'Restore', 'anna');
        self::assertSame($counts, [$result->count, $result->skipped, $result->locked]);
    }

    /**
     * @return iterable<string, array{0: \Closure(self, int): void, 1: RestoreEffect, 2: array{int, int, int}}>
     */
    public static function laterStates(): iterable
    {
        yield 'untouched' => [static function (self $t, int $id): void {}, RestoreEffect::Reset, [1, 0, 0]];
        yield 'old color again' => [static function (self $t, int $id): void { $t->recolor($id, '#0000ff'); }, RestoreEffect::Reverted, [0, 1, 0]];
        yield 'another color' => [static function (self $t, int $id): void { $t->recolor($id, '#00ff00'); }, RestoreEffect::Changed, [0, 1, 0]];
        yield 'locked' => [static function (self $t, int $id): void { $t->lock($id); }, RestoreEffect::Locked, [0, 0, 1]];
        yield 'deleted' => [static function (self $t, int $id): void { $t->delete($id); }, RestoreEffect::Deleted, [0, 1, 0]];
    }

    /**
     * apply() never writes such an entry, but a backup file may hold one.
     */
    public function testPreviewOfAnUnchangedColor(): void
    {
        $id = $this->createCustomer('#0000ff');
        $this->lock($id);
        mkdir($this->dataDirectory . '/farbfaecher');
        $backup = 'backup-20260101-000000-abcdef';
        $change = ['key' => 'customer:' . $id, 'name' => 'Test', 'old' => '#0000ff', 'new' => '#0000ff'];
        file_put_contents($this->dataDirectory . '/farbfaecher/' . $backup . '.json', json_encode(['changes' => [$change]]));

        self::assertSame(RestoreEffect::Unchanged, $this->writer->preview($backup)?->entries[0]->effect);
        $result = $this->writer->restore($backup, 'Restore', 'anna');
        self::assertSame([0, 0, 0], [$result->count, $result->skipped, $result->locked]);
    }

    public function testNoPreviewOfAnUnknownBackup(): void
    {
        self::assertNull($this->writer->preview('backup-20260101-000000-abcdef'));
    }

    /**
     * The new backup and the newest 99 of the others stay. Foreign files in the folder are never touched.
     */
    public function testKeepsNewestHundredBackups(): void
    {
        $dir = $this->fillFolder('backup-20200101-%06d-abcdef.json', 120);
        $foreign = ['notes.txt', 'backup-old.json', 'backup-20100101-000000-abcdef.json.bak'];
        foreach ($foreign as $name) {
            touch($dir . '/' . $name);
        }

        $result = $this->writer->apply(['customer:' . $this->createCustomer('#0000ff') => '#ff0000'], 'Label', 'anna');

        $expected = [...$foreign, $result->backupId . '.json'];
        foreach (range(21, 119) as $number) {
            $expected[] = sprintf('backup-20200101-%06d-abcdef.json', $number);
        }
        sort($expected);
        self::assertSame($expected, $this->files($dir));
    }

    /**
     * The clock was wrong once: every other backup looks newer than the one just written.
     */
    public function testNeverDeletesTheBackupJustWritten(): void
    {
        $dir = $this->fillFolder('backup-20990101-%06d-abcdef.json', 100);

        $result = $this->writer->apply(['customer:' . $this->createCustomer('#0000ff') => '#ff0000'], 'Label', 'anna');

        self::assertTrue($this->writer->hasBackup((string) $result->backupId));
        // the misdated ones stay until their time has come
        self::assertCount(101, $this->files($dir));

        // the next change does not take it either
        $this->writer->apply(['customer:' . $this->createCustomer('#0000ff') => '#ff0000'], 'Label', 'anna');
        self::assertTrue($this->writer->hasBackup((string) $result->backupId));
    }

    /**
     * Names hold the local time of the user: 05:00 in New York is later than 10:00 in Berlin.
     */
    public function testDeletesTheOldestAcrossTimeZones(): void
    {
        $dir = $this->fillFolder('backup-20200102-%06d-abcdef.json', 98);
        $this->writeFile($dir . '/backup-20200101-100000-abcdef.json', new \DateTimeImmutable('2020-01-01T10:00:00+01:00'));
        $this->writeFile($dir . '/backup-20200101-050000-abcdef.json', new \DateTimeImmutable('2020-01-01T05:00:00-05:00'));

        $this->writer->apply(['customer:' . $this->createCustomer('#0000ff') => '#ff0000'], 'Label', 'anna');

        self::assertFileExists($dir . '/backup-20200101-050000-abcdef.json');
        self::assertFileDoesNotExist($dir . '/backup-20200101-100000-abcdef.json');
    }

    /**
     * The clock was set back a little since the last change, so its backup is the newest and still in the future.
     */
    public function testKeepsABackupFromTheNearFuture(): void
    {
        $dir = $this->fillFolder('backup-20200102-%06d-abcdef.json', 99);
        $fresh = $dir . '/backup-20200103-000000-abcdef.json';
        $this->writeFile($fresh, new \DateTimeImmutable('+5 minutes'));

        $this->writer->apply(['customer:' . $this->createCustomer('#0000ff') => '#ff0000'], 'Label', 'anna');

        self::assertFileExists($fresh);
    }

    /**
     * What cannot be read might be a state somebody still needs.
     */
    public function testKeepsUnreadableBackups(): void
    {
        $dir = $this->fillFolder('backup-20200102-%06d-abcdef.json', 100);
        file_put_contents($dir . '/backup-20200101-000000-abcdef.json', '{"created": ');

        $this->writer->apply(['customer:' . $this->createCustomer('#0000ff') => '#ff0000'], 'Label', 'anna');

        self::assertFileExists($dir . '/backup-20200101-000000-abcdef.json');
    }

    public function testFailedCleanupKeepsTheChange(): void
    {
        $dir = $this->fillFolder('backup-20200101-%06d-abcdef.json', 101);
        $id = $this->createCustomer('#0000ff');

        UnlinkFailure::$active = true;
        try {
            $result = $this->writer->apply(['customer:' . $id => '#ff0000'], 'Label', 'anna');
        } finally {
            UnlinkFailure::$active = false;
        }

        self::assertSame([1, '#ff0000'], [$result->count, $this->storedColor($id)]);
        self::assertCount(102, $this->files($dir));

        // tried again after the next change
        $this->writer->apply(['customer:' . $id => '#00ff00'], 'Label', 'anna');
        self::assertCount(100, $this->files($dir));
    }

    public function testNoCleanupWithoutAChange(): void
    {
        $dir = $this->fillFolder('backup-20200101-%06d-abcdef.json', 101);

        $this->writer->apply(['customer:' . $this->createCustomer('#0000ff') => '#0000ff'], 'Label', 'anna');

        self::assertCount(101, $this->files($dir));
    }

    /**
     * @param string $pattern file name with a place for the number
     * @return string the backup folder
     */
    private function fillFolder(string $pattern, int $count): string
    {
        $first = new \DateTimeImmutable(sscanf($pattern, 'backup-%8s')[0] . ' UTC');
        $dir = $this->dataDirectory . '/farbfaecher';
        mkdir($dir);
        for ($number = 0; $number < $count; $number++) {
            $this->writeFile($dir . '/' . sprintf($pattern, $number), $first->modify('+' . $number . ' seconds'));
        }

        return $dir;
    }

    private function writeFile(string $file, \DateTimeImmutable $created): void
    {
        file_put_contents($file, json_encode(['created' => $created->format(\DATE_ATOM), 'changes' => []], \JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string> sorted names
     */
    private function files(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    public function testHistoryIsPagedNewestFirst(): void
    {
        mkdir($this->dataDirectory . '/farbfaecher');
        // ids carry the date: day 01 is the oldest of 25
        $ids = [];
        for ($day = 1; $day <= 25; $day++) {
            $ids[] = $id = sprintf('backup-202601%02d-000000-abcdef', $day);
            file_put_contents($this->dataDirectory . '/farbfaecher/' . $id . '.json', json_encode(['label' => $id, 'changes' => []]));
        }
        $newestFirst = array_reverse($ids);

        self::assertSame(\array_slice($newestFirst, 0, 20), array_column($this->history(), 'id'));
        self::assertSame(\array_slice($newestFirst, 20), array_column($this->history(2), 'id'));
        self::assertSame([25, 2], [$this->writer->listBackups()->getNbResults(), $this->writer->listBackups()->getNbPages()]);

        // out of range: last and first page
        self::assertSame($this->history(2), $this->history(99));
        self::assertSame($this->history(1), $this->history(-3));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function history(int $page = 1): array
    {
        return iterator_to_array($this->writer->listBackups($page), false);
    }

    private function recolor(int $id, string $color): void
    {
        $this->writer->apply(['customer:' . $id => $color], 'Later', 'ben');
    }

    private function delete(int $id): void
    {
        $customer = $this->entityManager->find(Customer::class, $id);
        self::assertNotNull($customer);
        $this->entityManager->remove($customer);
        $this->entityManager->flush();
    }

    private function createCustomer(?string $color): int
    {
        $customer = new Customer('Test ' . bin2hex(random_bytes(4)));
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $customer->setColor($color);
        $this->entityManager->persist($customer);
        $this->entityManager->flush();

        return (int) $customer->getId();
    }

    private function lock(int $id): void
    {
        $customer = $this->entityManager->find(Customer::class, $id);
        self::assertNotNull($customer);
        $customer->setMetaField((new CustomerMeta())->setName(GraphBuilder::LOCK_META_FIELD)->setValue('1'));
        $this->entityManager->persist($customer);
        $this->entityManager->flush();
    }

    private function storedColor(int $id): ?string
    {
        $color = $this->entityManager->getConnection()->fetchOne('SELECT color FROM kimai2_customers WHERE id = ?', [$id]);

        return $color === false ? null : $color;
    }
}
