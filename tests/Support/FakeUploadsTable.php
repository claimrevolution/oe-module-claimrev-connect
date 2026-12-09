<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClaimRevConnector\Tests\Support;

use ClaimRevStubState;
use OpenEMR\Modules\ClaimRevConnector\ClaimUpload;

/**
 * A tiny in-memory stand-in for mod_claimrev_uploads, the send lock and the
 * automation state, installed as ClaimRevStubState's responder. It answers
 * the queries ClaimUpload and ClaimUploadRepository run by what they are, so
 * a test can run two senders against the same rows and see who uploads.
 * Anything it does not recognise falls through to the FIFO queue.
 */
final class FakeUploadsTable
{
    /** @var array<int, array<string, mixed>> id => row */
    public array $rows = [];

    /** @var array<string, string> automation state name => value */
    public array $state = [];

    /**
     * True once a `GET_LOCK` call has succeeded and no matching
     * `RELEASE_LOCK` has run yet. This models MySQL's real behaviour across
     * two separate connections: GET_LOCK is re-entrant on a single
     * connection (the same connection can "acquire" a lock it already
     * holds), but every call here comes from a separate, independent
     * sender, so each GET_LOCK is treated as a fresh contender for the
     * lock rather than a reentrant call. No production code path nests
     * ClaimUpload::run() calls on the same connection; testTwoOverlappingRunsUploadTheFileOnce
     * models two concurrent runs (two connections), not one run calling
     * itself.
     */
    public bool $lockHeld = false;

    public int $partnerId = 4;

    public string $now = '2026-12-09 12:00:00';

    public function __construct()
    {
        ClaimRevStubState::$responder = fn (string $sql, array $binds): mixed => $this->answer($sql, $binds);
    }

    public function addRow(int $id, string $file, string $status = ClaimUpload::STATUS_WAITING, int $age = 10): void
    {
        $this->rows[$id] = [
            'id' => $id,
            'x12_filename' => $file,
            'status' => $status,
            'attempts' => 0,
            'age_minutes' => $age,
            'claim_token' => null,
            'messages' => null,
            'uploaded_bytes' => null,
            'uploaded_sha256' => null,
            'uploaded_mtime' => null,
            'attempt_bytes' => null,
            'attempt_sha256' => null,
        ];
    }

    /** @return list<array<string, mixed>> Waiting rows, as fetchWaiting returns them. */
    public function waiting(): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            if ($row['status'] === ClaimUpload::STATUS_WAITING) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @param array<int|string, mixed> $binds */
    private function answer(string $sql, array $binds): mixed
    {
        if (str_contains($sql, 'GET_LOCK(')) {
            if ($this->lockHeld) {
                return 0;
            }
            $this->lockHeld = true;
            return 1;
        }
        if (str_contains($sql, 'RELEASE_LOCK(')) {
            $this->lockHeld = false;
            return true;
        }
        if (str_contains($sql, 'FROM mod_claimrev_automation_state')) {
            return $this->state[(string) $binds[0]] ?? null;
        }
        if (str_starts_with($sql, 'INSERT INTO mod_claimrev_automation_state')) {
            $this->state[(string) $binds[0]] = (string) $binds[1];
            return true;
        }
        if ($sql === 'SELECT NOW() AS now') {
            return $this->now;
        }
        if (str_starts_with($sql, 'SELECT id FROM x12_partners')) {
            return $this->partnerId;
        }
        if (str_starts_with($sql, 'SELECT x12_sftp_local_dir')) {
            return '';
        }
        if (str_contains($sql, 'information_schema.columns')) {
            return [
                ['column_name' => 'claim_token'],
                ['column_name' => 'uploaded_bytes'],
                ['column_name' => 'uploaded_sha256'],
                ['column_name' => 'uploaded_mtime'],
                ['column_name' => 'attempt_bytes'],
                ['column_name' => 'attempt_sha256'],
            ];
        }
        if (str_contains($sql, 'AS age_minutes')) {
            return $this->waiting();
        }
        if (str_contains($sql, 'uploaded_sha256 IS NOT NULL')) {
            return array_values(array_filter(
                $this->rows,
                static fn (array $r): bool => $r['status'] === ClaimUpload::STATUS_SUCCESS && $r['uploaded_sha256'] !== null
            ));
        }
        if (str_starts_with($sql, 'SELECT status, claim_token FROM mod_claimrev_uploads')) {
            $row = $this->rows[(int) $binds[0]] ?? null;
            return $row === null ? false : ['status' => $row['status'], 'claim_token' => $row['claim_token']];
        }
        if (str_contains($sql, 'SET status = ?, claim_token = ?')) {
            [$status, $token, $bytes, $sha256, $id, $from] = $binds;
            if (isset($this->rows[$id]) && $this->rows[$id]['status'] === $from) {
                $this->rows[$id]['status'] = $status;
                $this->rows[$id]['claim_token'] = $token;
                $this->rows[$id]['attempts']++;
                $this->rows[$id]['attempt_bytes'] = $bytes;
                $this->rows[$id]['attempt_sha256'] = $sha256;
            }
            return true;
        }
        if (str_contains($sql, 'uploaded_bytes = ?, uploaded_sha256 = ?')) {
            [$status, $bytes, $sha, $mtime, $id] = $binds;
            $this->rows[$id]['status'] = $status;
            $this->rows[$id]['uploaded_bytes'] = $bytes;
            $this->rows[$id]['uploaded_sha256'] = $sha;
            $this->rows[$id]['uploaded_mtime'] = $mtime;
            return true;
        }
        if (str_starts_with($sql, 'UPDATE mod_claimrev_uploads SET status = ?, messages = ?, updated_at = NOW() WHERE id = ?')) {
            $id = $binds[2];
            $guard = $binds[3] ?? null;
            if (isset($this->rows[$id]) && ($guard === null || $this->rows[$id]['status'] === $guard)) {
                $this->rows[$id]['status'] = $binds[0];
                $this->rows[$id]['messages'] = $binds[1];
            }
            return true;
        }
        if (str_starts_with($sql, 'UPDATE mod_claimrev_uploads SET messages = ?')) {
            $this->rows[$binds[1]]['messages'] = $binds[0];
            return true;
        }
        return ClaimRevStubState::PASS;
    }
}
