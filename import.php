<?php
declare(strict_types=1);

namespace Rcg\Division;

use Bitrix\Main\Result;
use WebIT\Helpers\DivisionUpdaterHelper;

// IP серверов, с которых 1С отправляет данные.
const ALLOWED_IPS = [];

final class ImportError extends \RuntimeException {}

ini_set('display_errors', '0');
$importBuffer = ob_get_level();
ob_start();

$importCount = 0;
$importError = null;
$importRow = 0;
$importStage = 'access';

try {
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? null, ALLOWED_IPS, true)) {
        throw new ImportError('access_denied');
    }

    $importStage = 'lock';
    $lockPath = sys_get_temp_dir() . '/division-' . hash('sha256', __FILE__) . '.lock';
    $importLock = fopen($lockPath, 'c');
    if (!$importLock || !flock($importLock, LOCK_EX | LOCK_NB, $busy)) {
        throw new ImportError(!empty($busy) ? 'busy' : 'lock_failed');
    }

    $importStage = 'input';
    $divisionCodes = readCodes();
    foreach ($divisionCodes as $login => $code) {
        ++$importRow;
        validatePair((string) $login, $code);
    }

    if ($divisionCodes) {
        $importRow = 0;
        $importStage = 'bitrix';
        define('NO_KEEP_STATISTIC', true);
        define('NO_AGENT_CHECK', true);
        require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

        $divisionUpdater = new DivisionUpdaterHelper();
        $importStage = 'update';
        foreach ($divisionCodes as $login => $code) {
            ++$importRow;
            $fields = ['UF_LOGIN' => $login, 'UF_CODE' => $code];
            $result = $divisionUpdater->addCodesBy1C($fields);
            if ($result === false || ($result instanceof Result && !$result->isSuccess())) {
                throw new ImportError('update_failed');
            }
            ++$importCount;
        }
    }
} catch (\Throwable $e) {
    // Исключения из Битрикса могут содержать SQL и данные сотрудников.
    $importError = match (true) {
        $e instanceof ImportError => $e->getMessage(),
        $e instanceof \JsonException => 'invalid_json',
        default => get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine(),
    };
}

while (ob_get_level() > $importBuffer) {
    if (!ob_end_clean()) {
        break;
    }
}

header('Content-Type: application/json; charset=utf-8');
if ($importError !== null) {
    error_log("division import: $importStage, row=$importRow, completed=$importCount, $importError");
    echo '{"RESULT":"error"}';
} else {
    error_log("division import: completed=$importCount");
    echo json_encode(['ALL' => $importCount, 'RESULT' => 'success']);
}
exit;

function readCodes(): array
{
    $limit = ini_parse_quantity(ini_get('post_max_size'));
    if ($limit > 0 && ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
        throw new ImportError('body_too_large');
    }

    $body = file_get_contents('php://input', false, null, 0, $limit > 0 ? $limit + 1 : null);
    if ($body === false || ($limit > 0 && strlen($body) > $limit)) {
        throw new ImportError('body_read_failed');
    }
    $start = strspn($body, " \t\r\n");
    if (($body[$start] ?? '') !== '{') {
        throw new ImportError('expected_object');
    }

    // json_decode оставляет только последний код повторного логина.
    $structure = preg_replace('~"(?:[^"\\\\]++|\\\\.)*+"~s', '', $body);
    if ($structure === null || strpbrk($structure, '[]') !== false || substr_count($structure, '{') !== 1) {
        throw new ImportError('invalid_structure');
    }
    $pairs = substr_count($structure, ':');
    unset($structure);

    $codes = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
    unset($body);
    if (count($codes) !== $pairs) {
        throw new ImportError('duplicate_login');
    }
    return $codes;
}

function validatePair(string $login, mixed $code): void
{
    if (trim($login) === '' || !preg_match('~\A[\p{L}\p{N}_.@+ /\\\\-]+\z~u', $login)) {
        throw new ImportError('invalid_login');
    }
    if (is_int($code) && $code >= 0) {
        return;
    }
    if (!is_string($code) || !preg_match('~\A[\p{L}\p{N}][\p{L}\p{N}_. :/-]*\z~u', $code)) {
        throw new ImportError('invalid_code');
    }
}
