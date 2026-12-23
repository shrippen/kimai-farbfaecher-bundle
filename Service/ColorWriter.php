<?php

/*
 * This file is part of the "FarbfaecherBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\FarbfaecherBundle\Service;

use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Utils\Pagination;
use Doctrine\ORM\EntityManagerInterface;
use KimaiPlugin\FarbfaecherBundle\Color\Oklab;
use KimaiPlugin\FarbfaecherBundle\Model\ColorNode;
use KimaiPlugin\FarbfaecherBundle\Model\RestoreEffect;
use KimaiPlugin\FarbfaecherBundle\Model\RestoreEntry;
use KimaiPlugin\FarbfaecherBundle\Model\RestorePreview;
use KimaiPlugin\FarbfaecherBundle\Model\WriteResult;
use Pagerfanta\Adapter\CallbackAdapter;

/**
 * Writes colors directly to the entities and keeps a JSON backup of every batch, so it can be undone.
 */
final class ColorWriter
{
    private const PAGE_SIZE = 20;
    /** older backups are deleted after the next change */
    private const MAX_BACKUPS = 100;
    private const BACKUP_ID = '/^backup-[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$/D';
    private const ENTITIES = [
        ColorNode::CUSTOMER => Customer::class,
        ColorNode::PROJECT => Project::class,
        ColorNode::ACTIVITY => Activity::class,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly string $dataDirectory,
    ) {
    }

    /**
     * Locked entities are left alone and counted, also if they were locked after the preview or the backup.
     *
     * @param array<string, string|null> $colors node key ("project:12") => hex color or null to remove the color
     * @throws BackupException nothing was changed, because it could not be undone
     */
    public function apply(array $colors, string $label, string $user): WriteResult
    {
        $backup = [];
        $entities = [];
        $locked = 0;
        foreach ($colors as $key => $color) {
            $entity = $this->find($key);
            $color = $color === null ? null : Oklab::normalizeHex($color);
            if ($entity === null || $entity->getColor() === $color) {
                continue;
            }
            if ($this->isLocked($entity)) {
                $locked++;
                continue;
            }

            $backup[] = ['key' => $key, 'name' => $entity->getName(), 'old' => $entity->getColor(), 'new' => $color];
            $entities[] = $entity;
        }

        if (\count($backup) === 0) {
            return new WriteResult(0, null, locked: $locked);
        }

        // backup first: a color without one could not be brought back
        $backupId = $this->writeBackup([
            'created' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'user' => $user,
            'label' => $label,
            'changes' => $backup,
        ]);

        foreach ($entities as $i => $entity) {
            $entity->setColor($backup[$i]['new']);
            // Kimai entities use the DEFERRED_EXPLICIT change tracking policy
            $this->entityManager->persist($entity);
        }

        $this->entityManager->flush();
        $this->deleteOldBackups($backupId);

        return new WriteResult(\count($backup), $backupId, locked: $locked);
    }

    /**
     * One page of the history, newest first; only the files of that page are read.
     *
     * @param int $page out of range gives the first or the last page
     * @return Pagination items: array{id: string, created: string, user: string, label: string, count: int}
     */
    public function listBackups(int $page = 1): Pagination
    {
        $files = $this->backupFiles();

        $history = new Pagination(new CallbackAdapter(
            static fn (): int => \count($files),
            fn (int $offset, int $length): array => $this->summaries(\array_slice($files, $offset, $length)),
        ));
        $history->setMaxPerPage(self::PAGE_SIZE);
        // Pagination itself turns a page behind the end into the last one
        $history->setCurrentPage(max(1, $page));

        return $history;
    }

    /**
     * @param list<string> $files backup files
     * @return list<array{id: string, created: string, user: string, label: string, count: int}>
     */
    private function summaries(array $files): array
    {
        $result = [];
        foreach ($files as $file) {
            $data = $this->readFile($file);
            if ($data === null) {
                continue;
            }
            $result[] = [
                'id' => basename($file, '.json'),
                'created' => (string) ($data['created'] ?? ''),
                'user' => (string) ($data['user'] ?? ''),
                'label' => (string) ($data['label'] ?? ''),
                'count' => \count($data['changes'] ?? []),
            ];
        }

        return $result;
    }

    public function hasBackup(string $backupId): bool
    {
        return $this->readBackup($backupId) !== null;
    }

    /**
     * What restore() would do with each change of the batch, null for an unknown backup.
     */
    public function preview(string $backupId): ?RestorePreview
    {
        $data = $this->readBackup($backupId);
        if ($data === null) {
            return null;
        }

        return new RestorePreview(
            $backupId,
            (string) ($data['created'] ?? ''),
            (string) ($data['user'] ?? ''),
            (string) ($data['label'] ?? ''),
            array_map($this->judge(...), array_values($data['changes'] ?? [])),
        );
    }

    /**
     * Restores the colors from before the given batch. The restore itself is backed up as well.
     * Entities whose color was changed again since then are left alone and counted as skipped.
     *
     * @throws BackupException nothing was changed, because it could not be undone
     */
    public function restore(string $backupId, string $label, string $user): WriteResult
    {
        $data = $this->readBackup($backupId);
        if ($data === null) {
            return new WriteResult(0, null);
        }

        $colors = [];
        $skipped = 0;
        foreach ($data['changes'] ?? [] as $change) {
            $entry = $this->judge($change);
            if ($entry->effect->isSkipped()) {
                $skipped++;
                continue;
            }
            // apply() leaves unchanged colors alone and counts the locked ones
            $colors[$entry->key] = $entry->old;
        }

        $result = $this->apply($colors, $label, $user);

        return new WriteResult($result->count, $result->backupId, $skipped, $result->locked);
    }

    /**
     * @param array<string, mixed> $change one entry of a backup
     */
    private function judge(array $change): RestoreEntry
    {
        $key = (string) $change['key'];
        $old = $change['old'] ?? null;
        $new = $change['new'] ?? null;
        $effect = $this->effect($this->find($key), $old, $new);

        return new RestoreEntry($key, (string) ($change['name'] ?? ''), $old, $new, $effect);
    }

    private function effect(Customer|Project|Activity|null $entity, ?string $old, ?string $new): RestoreEffect
    {
        if ($entity === null) {
            return RestoreEffect::Deleted;
        }

        $current = $entity->getColor();
        $target = $old === null ? null : Oklab::normalizeHex($old);
        if ($current !== $new) {
            return $current === $target ? RestoreEffect::Reverted : RestoreEffect::Changed;
        }
        if ($current === $target) {
            return RestoreEffect::Unchanged;
        }

        return $this->isLocked($entity) ? RestoreEffect::Locked : RestoreEffect::Reset;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readBackup(string $backupId): ?array
    {
        if (preg_match(self::BACKUP_ID, $backupId) !== 1) {
            return null;
        }

        return $this->readFile($this->backupFile($backupId));
    }

    /**
     * @param string $key node key, e.g. "project:12"
     */
    private function find(string $key): Customer|Project|Activity|null
    {
        [$type, $id] = explode(':', $key, 2) + [1 => ''];
        if (!\array_key_exists($type, self::ENTITIES) || !ctype_digit($id)) {
            return null;
        }

        return $this->entityManager->find(self::ENTITIES[$type], (int) $id);
    }

    private function isLocked(Customer|Project|Activity $entity): bool
    {
        return (bool) $entity->getMetaField(GraphBuilder::LOCK_META_FIELD)?->getValue();
    }

    /**
     * @param array<string, mixed> $data
     * @return string backup id, e.g. "backup-20260926-113346-9a3c35"
     * @throws BackupException
     */
    private function writeBackup(array $data): string
    {
        $dir = $this->getDirectory();
        // "@": the exception reports the failure with its reason
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BackupException('Cannot create backup directory ' . $dir . ': ' . $this->lastError());
        }

        $id = 'backup-' . (new \DateTimeImmutable())->format('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $file = $this->backupFile($id);
        $json = json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        // a full disk writes only a part
        if (@file_put_contents($file, $json) !== \strlen($json)) {
            $reason = $this->lastError();
            @unlink($file);
            throw new BackupException('Cannot write backup ' . $file . ': ' . $reason);
        }

        return $id;
    }

    /**
     * Keeps the given backup and the newest of the others. A file that cannot be deleted stays and is tried
     * again after the next change; the colors are written already.
     */
    private function deleteOldBackups(string $newBackupId): void
    {
        $now = time();
        $written = [];
        foreach (array_diff($this->backupFiles(), [$this->backupFile($newBackupId)]) as $file) {
            // not by name: it holds the local time of the user who made the change
            $time = strtotime((string) ($this->readFile($file)['created'] ?? ''));
            // unreadable or from the future (the clock was wrong): the age is unknown, so it stays and does not count
            if ($time === false || $time > $now) {
                continue;
            }
            $written[$file] = $time;
        }

        arsort($written);
        foreach (\array_slice(array_keys($written), self::MAX_BACKUPS - 1) as $file) {
            @unlink($file);
        }
    }

    /**
     * @return list<string> paths of the own backups, newest first; other files in the folder are left out
     */
    private function backupFiles(): array
    {
        $files = glob($this->getDirectory() . '/backup-*.json') ?: [];
        $own = array_filter($files, static fn (string $file) => preg_match(self::BACKUP_ID, basename($file, '.json')) === 1);
        rsort($own);

        return $own;
    }

    private function lastError(): string
    {
        return error_get_last()['message'] ?? 'unknown reason';
    }

    private function backupFile(string $backupId): string
    {
        return $this->getDirectory() . '/' . $backupId . '.json';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readFile(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);

        return \is_array($data) ? $data : null;
    }

    private function getDirectory(): string
    {
        return rtrim($this->dataDirectory, '/') . '/farbfaecher';
    }
}
