<?php

namespace App\Controllers;

trait ClinicalPrint
{
    private function recordPrint(string $html, string $name, int $clinic, string $type, int $id, string $purpose, string $path, array $record)
    {
        $action = $this->request->is('post') ? '' : view('components/print_preview', ['printAction' => $path]);
        return $this->printDocument($html, $name, $clinic, $type, $id, $purpose, $action,
            \App\Services\RecordPrintScope::header($clinic, $type, $id, $purpose, $record));
    }

    private function printDocument(string $html, string $fileName, int $clinicId, string $entity, int $id, string $purpose, string $liveAction = '', ?string $scope = null)
    {
        $response = $this->response->noCache()->setContentType('text/html');
        $live = $liveAction === '' ? $html : str_replace('</header>', '</header>' . $liveAction, $html);
        if (!$this->request->is('post')) {
            return $response->setBody($live);
        }

        // The session lock serializes retries. Claim before storage, including ambiguous failures.
        $key = $this->request->getPost('print_request');
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            return $response->setStatusCode(400)->setBody('');
        }
        $claims = session()->get('clinical_print_requests') ?? [];
        $identity = "$clinicId:$entity:$id:$key";
        $recordPrint = \App\Services\RecordPrintScope::applies($purpose);
        if ($recordPrint) {
            $identity = "record:$key";
            $context = [$clinicId, (int) session('user_id'), $entity, $id, $purpose, $scope];
            if (array_key_exists($identity, $claims) && ($scope === null || $claims[$identity] !== $context)) {
                return $response->setStatusCode(409)->setBody('');
            }
        }
        if ($purpose === 'odontogram_print') {
            $identity = "chart:$key";
            $context = [$clinicId, $id, (int) session('user_id'), $fileName];
            if (isset($claims[$identity]) && $claims[$identity] !== $context) {
                return $response->setStatusCode(409)->setBody(esc(lang('Studio.chartOutputError')));
            }
        }
        if (!isset($claims[$identity])) {
            $claims[$identity] = $context ?? true;
            session()->set('clinical_print_requests', $claims);
            try {
                if (!$recordPrint || $scope !== null) {
                    $this->storageService->storeExport($scope . $html, $fileName, 'text/html', $clinicId, $entity, $id, $purpose);
                }
            } catch (\Throwable $error) {
                log_message('warning', 'Clinical print archive failed: event={event} id={id} exception={exception}', [
                    'event' => strtoupper($entity) . '_PRINT_EXPORT_' . ($error instanceof \CodeIgniter\Exceptions\PageNotFoundException ? 'BLOCKED' : 'FAILED'),
                    'id' => $id,
                    'exception' => get_class($error),
                ]);
            }
        }

        // Optional archive failure and session replay must never bypass a concurrent correction.
        if (\App\Services\ExaminationError::outputBlocked(db_connect(), $clinicId, $entity, $id, $purpose, $fileName)) {
            return $response->setStatusCode(409)->setBody('');
        }

        // Keep the archive passive. Only the live print tab opens the native dialog.
        return $response->setBody(str_replace('</body>', '<script>window.print()</script></body>', $live));
    }
}
