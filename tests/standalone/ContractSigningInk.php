<?php
declare(strict_types=1);

// Run directly in a fresh CLI process. Synthetic reads only, with no app or DB bootstrap.
namespace CodeIgniter\Database {
    final class BaseConnection
    {
        public int $transDepth = 0;
        public array $rows = [];
        public function transStatus(): bool { return true; }
        public function transBegin(): bool { return ++$this->transDepth === 1; }
        public function transCommit(): bool { return --$this->transDepth === 0; }
        public function transRollback(): bool { return --$this->transDepth === 0; }
        public function query(string $sql, array $args): object
        {
            if (!preg_match('/^SELECT .*? FROM (\w+) /', $sql, $match) || !isset($this->rows[$match[1]])) {
                throw new \LogicException('Unexpected operation');
            }
            return new class($this->rows[$match[1]]) {
                public function __construct(private array $rows) {}
                public function getResultArray(): array { return $this->rows; }
            };
        }
    }
}
namespace App\Models {
    final class ActivityLogModel
    {
        public function supportsKioskContractSigning(): bool { return true; }
    }
}
namespace {
    use App\Services\ContractSigningService;
    use CodeIgniter\Database\BaseConnection;

    if (PHP_SAPI !== 'cli') exit(1);
    foreach (['ContractSigningService', 'ContractPresentation', 'ContractDocumentJournal', 'OdontogramSvgSnapshotService'] as $file) {
        require __DIR__ . '/../../app/Services/' . $file . '.php';
    }

    final class SyntheticSigning extends ContractSigningService
    {
        public function __construct(BaseConnection $db)
        {
            (new ReflectionProperty(parent::class, 'db'))->setValue($this, $db);
            (new ReflectionProperty(parent::class, 'journal'))->setValue($this, new class extends App\Services\ContractDocumentJournal {
                public function publish(int $clinicId, int $contractId, string $html, array $metadata): array { return []; }
                public function verify(array $artifact): bool { return true; }
            });
            (new ReflectionProperty(parent::class, 'audit'))->setValue($this, new App\Models\ActivityLogModel());
        }

        // The replay test uses a synthetic document in place of the upload store.
        public function verifyAttachment(array $a, ?string &$bytes = null): bool
        {
            $bytes = 'Synthetic document';
            return hash('sha256', $bytes) === $a['file_hash'];
        }
    }

    function chunk(string $type, string $bytes): string
    {
        return pack('N', strlen($bytes)) . $type . $bytes . pack('N', crc32($type . $bytes));
    }
    function png(int $type, string $row, string $extra = '', int $width = 2, int $height = 1): string
    {
        $header = pack('NNCCCCC', $width, $height, 8, $type, 0, 0, 0);
        return "\x89PNG\r\n\x1a\n" . chunk('IHDR', $header) . $extra
            . chunk('IDAT', gzcompress("\0" . $row)) . chunk('IEND', '');
    }
    function uri(string $bytes): string { return 'data:image/png;base64,' . base64_encode($bytes); }

    $db = new BaseConnection();
    $service = new SyntheticSigning($db);
    $contract = ['clinic_id'=>7, 'id'=>11, 'patient_id'=>13, 'created_by'=>17, 'examination_id'=>null, 'status'=>'draft'];
    $snapshot = ['id'=>19];
    $db->rows = [
        'clinics'=>[['id'=>7]], 'patients'=>[['id'=>13, 'status'=>'active', 'deleted_at'=>null]], 'users'=>[], 'treatment_contracts'=>[$contract],
        'treatment_contract_items'=>[], 'treatment_contract_odontogram_snapshots'=>[$snapshot],
        'treatment_contract_signatures'=>[], 'file_attachments'=>[], 'activity_logs'=>[],
    ];
    $revision = $service->immutableConsentFingerprint($contract, [], $snapshot);
    $passed = $failed = 0;
    $check = static function (string $case, string $input, string $expected, string $actor, ?int $staff,
        string $reviewed, int $patient = 13) use ($db, $service, &$passed, &$failed): void {
        $before = $db->rows;
        try {
            $result = $service->sign(7, 11, $patient, 'Signer', $input, $actor, $staff, '', '',
                static function ($data) use ($input, $db): never {
                    if ($db->transDepth !== 0 || $data['signature']['signature_data'] !== $input) {
                        throw new LogicException('Locked renderer or altered signature');
                    }
                    throw new RuntimeException('RENDER'); // Stop before publication.
                }, null, $reviewed);
            $actual = $result['signature']['id'] === 23 && $result['attachment']['id'] === 29
                && $result['signature']['signature_data'] === $input ? 'REPLAY' : 'Unexpected winner';
        } catch (RuntimeException $e) {
            $actual = explode(':', $e->getMessage())[0];
        }
        if ($actual !== $expected || $db->transDepth !== 0 || $before !== $db->rows) {
            ++$failed;
            echo "$actor $case expected $expected, got $actual\n";
        } else {
            ++$passed;
        }
    };

    $white = "\xff\xff\xff";
    $black = "\0\0\0";
    $clear = $black . "\0";
    $ink = png(6, $clear . "\x11\x18\x27\xff");
    $palette = chunk('PLTE', $black . $white) . chunk('tRNS', "\0\xff");
    // Previously used as a success fixture. Header parses, IDAT checksum is invalid.
    $legacy = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aG5kAAAAASUVORK5CYII=';
    $decoder = function_exists('imagecreatefrompng') && function_exists('imagecreatefromstring');
    $invalid = 'SIGN_ERR_MISSING_INPUT';
    if (($argv[1] ?? '') === '--canvas') {
        $inputs = json_decode(stream_get_contents(STDIN), true, 4, JSON_THROW_ON_ERROR);
        $check('untouched canvas', $inputs[0], $invalid, 'staff', 17, $revision);
        $check('cleared canvas', $inputs[1], $invalid, 'staff', 17, $revision);
        $check('drawn canvas', $inputs[2], 'RENDER', 'staff', 17, $revision);
        exit($failed || $passed !== 3 ? 1 : 0);
    }
    if ($decoder) {
        try {
            $service->sign(7, 11, 13, 'Signer', uri($ink), 'kiosk', null, '', '',
                static function () use ($db): string {
                    $db->rows['patients'][0]['status'] = 'inactive';
                    return str_repeat('Synthetic', 10);
                }, null, $revision);
            throw new LogicException('Consent accepted after patient deactivation');
        } catch (RuntimeException $e) {
            if (!str_starts_with($e->getMessage(), 'SIGN_ERR_NOT_FOUND:') || $db->transDepth !== 0) throw $e;
            ++$passed;
        }
        $db->rows['patients'][0]['status'] = 'active';
    }
    foreach (['staff'=>17, 'kiosk'=>null] as $actor=>$staff) {
        $test = static fn($case, $input, $expected) => $check($case, $input, $expected, $actor, $staff, $revision);
        foreach ([
            'untouched'=>png(6, $clear . $clear),
            'transparent colors'=>png(6, $clear . "\x40\x10\xff\0"),
            'opaque white'=>png(2, $white . $white),
            'white on clear'=>png(6, $clear . $white . "\xff"),
            'transparent palette'=>png(3, "\0\1", $palette),
            'RGB transparency key'=>png(2, $black . $white, chunk('tRNS', $black . $black)),
            'grayscale transparency key'=>png(0, "\0\xff", chunk('tRNS', "\0\0")),
            'truncated'=>substr($ink, 0, -1),
            'bad checksum'=>base64_decode(explode(',', $legacy)[1]),
        ] as $case=>$bytes) {
            $test($case, uri($bytes), $decoder ? $invalid : 'SIGN_ERR_DECODER');
        }
        foreach (['one pixel'=>$ink, 'partial alpha'=>png(6, $clear . $black . "\x20"),
            'RGB'=>png(2, $white . $black), 'indexed'=>png(3, "\0\1", chunk('PLTE', $black . $white))] as $case=>$bytes) {
            $test($case, uri($bytes), $decoder ? 'RENDER' : 'SIGN_ERR_DECODER');
        }
        $test('width limit', uri(png(6, $clear, '', 4097)), $invalid);
        $test('pixel limit', uri(png(6, $clear, '', 4096, 1025)), $invalid);
        $test('byte limit', uri($ink . str_repeat(' ', 1048576)), $invalid);
        $test('bad encoding', uri($ink) . '!', $invalid);
        $check('stale', uri($ink), 'SIGN_ERR_STALE', $actor, $staff, 'old');
        $check('wrong patient', uri($ink), 'SIGN_ERR_NOT_FOUND', $actor, $staff, $revision, 71);

        $draft = $db->rows;
        if ($actor === 'kiosk') {
            foreach ([['status'=>'inactive'], ['deleted_at'=>'2026-01-01'], ['status'=>null]] as $change) {
                $db->rows['patients'][0] = $change + $draft['patients'][0];
                $test('unavailable patient', uri($ink), 'SIGN_ERR_NOT_FOUND');
            }
            $db->rows['patients'][0] = ['id'=>13, 'status'=>'inactive', 'deleted_at'=>'2026-01-01'];
        }
        $meta = ['operation'=>str_repeat('a', 32), 'source_fingerprint'=>str_repeat('b', 64),
            'actor_type'=>$actor, 'staff_user_id'=>$staff, 'signature_id'=>23, 'signer_name'=>'Signer',
            'consent_fingerprint'=>$revision, 'artifact_sha256'=>hash('sha256', 'Synthetic document')];
        $db->rows['treatment_contracts'] = [['status'=>'signed', 'signed_at'=>'2026-01-01',
            'signature_meta_json'=>json_encode($meta), 'signed_attachment_id'=>29,
            'signature_hash'=>hash('sha256', $revision . "\nSigner\n" . $legacy)] + $contract];
        $db->rows['treatment_contract_signatures'] = [['id'=>23, 'signer_name'=>'Signer',
            'signature_data'=>$legacy, 'signed_at'=>'2026-01-01']];
        $db->rows['file_attachments'] = [['id'=>29, 'created_by'=>$staff, 'mime_type'=>'text/html',
            'file_path'=>'clinic_7/contract_11_' . $meta['operation'] . '.html', 'file_hash'=>$meta['artifact_sha256']]];
        $db->rows['activity_logs'] = [['user_id'=>$staff, 'metadata'=>json_encode($meta)]];
        $test('unchanged historical retry', $legacy, 'REPLAY');
        $test('different data', uri($ink), 'SIGN_ERR_CONFLICT');
        $db->rows['activity_logs'] = [];
        $test('missing audit', $legacy, 'SIGN_ERR_PARTIAL_STATE');
        $db->rows = $draft;
    }
    echo "Contract signing (", $decoder ? 'PNG' : 'no decoder', ") $passed passed, $failed failed\n";
    exit($failed ? 1 : 0);
}
