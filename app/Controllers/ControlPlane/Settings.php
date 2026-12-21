<?php

namespace App\Controllers\ControlPlane;

use App\Controllers\BaseController;
use App\Libraries\PlatformFormResult;
use App\Libraries\PlatformSettingsReview as Review;
use App\Libraries\RecordChanged;
use App\Libraries\RecordRevision;
use App\Models\ClinicModel;
use App\Models\ControlPlaneAuditModel;
use App\Models\EmailTemplateModel;
use App\Models\PlatformSecretModel;
use App\Models\SettingsModel;
use App\Services\ControlPlaneAuditService;
use App\Services\PlatformSettingsLock;
use App\Services\RetentionService;
use App\Services\SettingsService;
use App\Services\WhatsAppTemplateRegistryService;
use CodeIgniter\Exceptions\PageNotFoundException;

class Settings extends BaseController
{
    protected $auditService;
    protected $settingsModel;
    protected WhatsAppTemplateRegistryService $whatsAppTemplateRegistry;

    public function __construct()
    {
        $this->auditService = new ControlPlaneAuditService();
        $this->settingsModel = new SettingsModel();
        $this->whatsAppTemplateRegistry = new WhatsAppTemplateRegistryService();
    }
    /**
     * GET /controlplane/settings
     */
    private const PAGES = [
        'platform'=>'Profile', 'system-preferences'=>'Defaults', 'working-hours'=>'Hours',
        'governance'=>'Governance', 'email-templates'=>'Email',
    ];
    private const WHATSAPP = [
        'overview'=>'Overview', 'policies'=>'ClinicPolicies', 'rollout'=>'Rollout',
        'templates'=>'Templates', 'credentials'=>'Credentials',
    ];

    private static function query(string $key): string
    {
        $value = service('request')->getGet($key);
        return is_string($value) ? trim($value) : '';
    }

    public function index()
    {
        $this->auditService->logEvent('surface_get', ['route'=>'/controlplane/settings']);
        $tab = self::query('tab');
        $tab = match ($tab) {
            'clinic-defaults' => 'system-preferences',
            'communications' => self::query('subtab') ?: 'email-templates',
            default => $tab,
        };
        if ($tab !== 'whatsapp-templates' && !isset(self::PAGES[$tab])) $tab = 'platform';
        $wa = self::query('wa_tab');
        if (!isset(self::WHATSAPP[$wa])) $wa = 'templates';

        $section = match ($tab) {
            'email-templates' => $this->emailEditor(),
            'whatsapp-templates' => match ($wa) {
                'credentials' => $this->secretMetadata() + $this->whatsAppFeedback($wa),
                'policies' => $this->clinicPolicies() + $this->whatsAppFeedback($wa),
                default => $this->templateEditor($wa),
            },
            default => $this->settingsEditor(self::PAGES[$tab]),
        };
        if ($tab !== 'whatsapp-templates') {
            $section = $this->recover($tab, $section);
        }
        $task = $tab === 'whatsapp-templates' ? self::WHATSAPP[$wa] : self::PAGES[$tab];
        return view('control_plane/settings', $section + [
            'feedback'=>[], 'wa_field_errors'=>[], 'language_form'=>null,
            'title'=>lang('Studio.ps' . $task) . ' · ' . lang('Studio.psTitle'),
            'activePage'=>$tab, 'waPage'=>$wa, 'task'=>$task,
            'pages'=>self::PAGES, 'waPages'=>self::WHATSAPP,
        ]);
    }

    private function settingsEditor(string $task): array
    {
        $settings = $revisions = [];
        foreach ($task === 'Governance' ? ['Exports', 'Audits'] : [$task] as $section) {
            $defaults = Review::DEFAULTS[$section];
            $stored = $this->settingsModel->globalValues(array_keys($defaults));
            $revisions[$section] = Review::revision($section, $stored);
            if ($revisions[$section] !== '') $settings += $stored + $defaults;
        }
        return compact('settings', 'revisions');
    }

    private function recover(string $tab, array $data): array
    {
        $id = $tab === 'email-templates' ? (int) self::query('template_id') : 0;
        $revisions = $data['revisions'];
        try {
            $result = PlatformFormResult::take(session(), "settings/$tab/$id", $this->request->getGet('result'),
                true, static fn(array $attempt) => Review::review($attempt, $revisions)) ?? [];
        } catch (PageNotFoundException) {
            $result = ['problem'=>'expired'];
        }
        if ($id && !$data['activeTemplate']) {
            $result = ['problem'=>'missing'];
        }
        if (isset($result['draft']) && $tab !== 'email-templates') {
            $data['settings'] = $result['draft'] + $data['settings'];
        }
        $data['feedback'] = $result;
        $data['platformOutcome'] = [
            'success'=>!empty($result['saved']) ? lang('UI.toastSaved') : null,
            'token'=>$result['languageRetry'] ?? null,
        ];
        return $data;
    }

    private function result(string $section, array $feedback, int $id = 0)
    {
        $tab = match ($section) {
            'Profile'=>'platform', 'Defaults'=>'system-preferences', 'Hours'=>'working-hours',
            'Exports', 'Audits'=>'governance', 'EditTemplate', 'NewTemplate'=>'email-templates',
        };
        $query = ['tab'=>$tab];
        if ($tab === 'email-templates') {
            if ($id) $query['template_id'] = $id;
            foreach (['q', 'status'] as $key) {
                $filter = $this->request->getPost('filter_' . $key);
                if (is_string($filter) && $filter !== '') $query[$key] = $filter;
            }
        }
        $query['result'] = PlatformFormResult::issue(session(), "settings/$tab/$id", ['section'=>$section] + $feedback);
        $anchor = $tab === 'email-templates' && !empty($feedback['saved']) ? '#template-editor' : '';
        return redirect()->to(base_url('controlplane/settings?' . http_build_query($query)) . $anchor);
    }

    private function invalid(string $section, array $draft, array $fields, int $id = 0, string $problem = 'invalid')
    {
        $revision = $section === 'NewTemplate' ? null : $this->request->getPost('record_revision');
        if ($section !== 'NewTemplate' && (!is_string($revision) || strlen($revision) !== 64)) {
            return $this->result($section, ['problem'=>'changed'], $id);
        }
        return $this->result($section, compact('problem', 'draft', 'fields', 'revision'), $id);
    }

    private function clinicPolicies(): array
    {
        $search = mb_substr(self::query('q'), 0, 100);
        $query = (new ClinicModel())->select('p.*, clinics.id AS clinic_id, clinics.name AS clinic_name')
            ->join('whatsapp_tenant_policies p', 'p.clinic_id = clinics.id', 'left');
        if ($search !== '') {
            $query->groupStart()->like('clinics.name', $search);
            if (ctype_digit($search)) $query->orWhere('clinics.id', (int) $search);
            $query->groupEnd();
        }
        $count = $query->countAllResults(false);
        $size = 25;
        $last = max(1, (int) ceil($count / $size));
        $page = max(1, min($last, (int) self::query('page')));
        $policies = $query->orderBy('clinics.name')->orderBy('clinics.id')->findAll($size, ($page - 1) * $size);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ($policies as &$policy) {
            $policy['limits_checked'] = \App\Services\WhatsAppCallQuota::hasPolicy($policy, $now);
        }
        unset($policy);
        return compact('policies', 'page', 'last', 'count', 'search');
    }

    private function emailEditor(): array
    {
        $statusFilter = strtolower(self::query('status'));
        $search = self::query('q');
        $activeTemplateId = (int) self::query('template_id');
        $templateModel = new EmailTemplateModel();
        $templateQuery = $templateModel->select('id,name,slug,subject,status,updated_at')->orderBy('id', 'DESC');
        if (in_array($statusFilter, ['active', 'draft'], true)) {
            $templateQuery = $templateQuery->where('status', $statusFilter);
        }
        if ($search !== '') {
            $templateQuery = $templateQuery->groupStart()
                ->like('name', $search)
                ->orLike('slug', $search)
                ->orLike('subject', $search)
                ->groupEnd();
        }
        $templates = $templateQuery->findAll();
        $totalTemplates = $templateModel->countAllResults();
        $activeTemplates = (new EmailTemplateModel())->where('status', 'active')->countAllResults();
        $draftTemplates = (new EmailTemplateModel())->where('status', 'draft')->countAllResults();
        $activeTemplate = $activeTemplateId ? $templateModel->find($activeTemplateId) : null;

        return [
            'revisions' => $activeTemplate ? ['EditTemplate'=>Review::email($activeTemplate)] : [],
            'templates' => $templates,
            'activeTemplate' => $activeTemplate,
            'templateStats' => [
                'total' => $totalTemplates,
                'active' => $activeTemplates,
                'draft' => $draftTemplates,
                'filtered' => count($templates),
            ],
            'templateFilters' => [
                'status' => $statusFilter,
                'q' => $search,
            ],
        ];
    }

    private function secretMetadata(): array
    {
        $secretModel = new PlatformSecretModel();
        $secretKeys = ['wa_access_token', 'wa_app_secret', 'wa_verify_token', 'wa_phone_number_id'];
        $secretRows = $secretModel->listMetadata($secretKeys);
        $secretsByKey = array_column($secretRows, null, 'secret_key');
        $waSecrets = [];
        foreach ($secretKeys as $key) {
            $waSecrets[] = $secretsByKey[$key] ?? [
                'secret_key' => $key,
                'rotated_at' => null,
                'rotated_by' => null,
                'rotation_note' => null,
                'created_at' => null,
                'updated_at' => null,
                'missing' => true,
            ];
        }

        return ['wa_secrets'=>$waSecrets];
    }

    private function whatsAppFeedback(string $pane, ?string $revision = null): array
    {
        $token = $this->request->getGet('result');
        try {
            // A missing or invalid pane must not recover the default editor's draft.
            if ($token !== null && ($this->request->getGet('tab') !== 'whatsapp-templates'
                || $this->request->getGet('wa_tab') !== $pane)) {
                throw new PageNotFoundException();
            }
            $result = PlatformFormResult::take(session(), "settings/whatsapp/$pane", $token,
                review: static function (array $result) use ($revision) {
                    if (isset($result['draft']) && $result['revision'] !== $revision) {
                        unset($result['draft'], $result['revision']);
                        $result['error'] = 'Studio.psWaConflict';
                    }
                    return $result;
                }) ?? [];
        } catch (PageNotFoundException) {
            $result = ['error'=>'PlatformSettings.expired'];
        }

        return [
            'wa_result'=>$result,
            'platformOutcome'=>[
                'success'=>isset($result['saved']) ? lang($result['saved']) : null,
                'error'=>isset($result['error']) ? lang($result['error']) : null,
                'token'=>$result['languageRetry'] ?? null,
            ],
        ];
    }

    private function templateEditor(string $pane): array
    {
        $triggerCatalogService = new \App\Services\WhatsAppTriggerCatalog();
        $waTriggerCatalog = $triggerCatalogService->all();
        $state = $this->whatsAppTemplateRegistry->editor();
        $feedback = $this->whatsAppFeedback($pane, $state[$pane] ?? null);
        $waGlobalTemplates = $state['config'];
        $waEditor = $waGlobalTemplates;
        $fieldErrors = [];
        $draft = $feedback['wa_result']['draft'] ?? null;
        if ($draft && $pane === 'templates') {
            $waEditor['trigger_templates'] = $draft['trigger_templates'];
            $waEditor['fallback_template'] = $draft['fallback_template'] + $waGlobalTemplates['fallback_template'];
            foreach ($waTriggerCatalog as $key => $_) {
                $fieldErrors[$key] = $triggerCatalogService->templateFieldErrors($key, $waEditor['trigger_templates'][$key] ?? []);
            }
        }
        $waTriggerReadiness = $this->whatsAppTemplateRegistry->getTriggerReadiness($waGlobalTemplates);

        return $feedback + [
            'wa_revisions'=>['templates'=>$state['templates'], 'rollout'=>$state['rollout']],
            'wa_global_templates' => $waGlobalTemplates,
            'wa_editor' => $waEditor,
            'wa_field_errors' => $fieldErrors,
            'wa_editor_readiness' => $waEditor === $waGlobalTemplates
                ? $waTriggerReadiness : $this->whatsAppTemplateRegistry->getTriggerReadiness($waEditor),
            'wa_trigger_catalog' => $waTriggerCatalog,
            'wa_trigger_readiness' => $waTriggerReadiness,
        ];
    }

    /**
     * POST /controlplane/settings/whatsapp-templates
     */
    public function updateWhatsAppTemplates()
    {
        $catalog = (new \App\Services\WhatsAppTriggerCatalog())->all();
        $registry = $this->whatsAppTemplateRegistry;
        $section = $this->request->getPost('wa_section');
        $rollout = $section === 'rollout';
        $pane = $rollout ? 'rollout' : 'templates';
        $finish = static function (array $feedback) use ($pane) {
            $token = PlatformFormResult::issue(session(), "settings/whatsapp/$pane", $feedback);
            return redirect()->to(base_url("controlplane/settings?tab=whatsapp-templates&wa_tab=$pane&result=$token"));
        };
        $invalid = static fn() => $finish(['error'=>'Studio.psReloadWhatsApp']);

        $revision = $this->request->getPost('wa_revision');
        if (!is_string($revision) || !preg_match('/^[0-9a-f]{64}$/D', $revision)) return $invalid();

        // These are independent forms. Never apply hidden or stale values from the other pane.
        if ($rollout) {
            $input = $this->request->getPost('global_trigger_toggles');
            if (!is_array($input) || count($input) !== count($catalog)) {
                return $invalid();
            }
            $toggles = [];
            foreach ($catalog as $key => $_) {
                if (!in_array($input[$key] ?? null, ['0', '1'], true)) {
                    return $invalid();
                }
                $toggles[$key] = (int) $input[$key];
            }
            $changes = $toggles;
        } elseif ($section === 'templates') {
            $input = $this->request->getPost('trigger_templates');
            $fallback = $this->request->getPost('fallback_template');
            if (!is_array($input) || count($input) !== count($catalog)
                || !is_string($fallback['name'] ?? null) || !is_string($fallback['reference_body_text'] ?? null)) {
                return $invalid();
            }
            $templates = [];
            foreach ($catalog as $key => $_) {
                $config = ['language' => WhatsAppTemplateRegistryService::FORCED_LANGUAGE];
                foreach (['name', 'header_param_key', 'body_param_keys', 'button_type', 'button_index', 'button_param_key',
                          'reference_header_text', 'reference_body_text', 'reference_button_text'] as $field) {
                    if (!is_string($input[$key][$field] ?? null)) {
                        return $invalid();
                    }
                    $config[$field] = trim($input[$key][$field]);
                }
                $config['button_index'] = SettingsService::normalizeToLatinDigits($config['button_index']);
                $body = str_replace('،', ',', $config['body_param_keys']);
                $config['body_param_keys'] = $body === '' ? [] : array_map('trim', explode(',', $body));
                $templates[$key] = $config;
            }
            $fallback = ['name' => trim($fallback['name']), 'reference_body_text' => trim($fallback['reference_body_text'])]
                + $registry->getGlobalFallbackTemplate();
            $errors = $registry->validateTriggerTemplates($templates);
            if ($errors !== []) {
                return $finish(['revision'=>$revision, 'draft'=>[
                    'trigger_templates'=>$templates,
                    'fallback_template'=>array_intersect_key($fallback, ['name'=>true, 'reference_body_text'=>true]),
                ]]);
            }
            $changes = ['trigger_templates'=>$templates, 'fallback_template'=>$fallback];
        } else {
            return $invalid();
        }

        $saved = $registry->saveEditor($section, $revision, $changes);
        if ($saved === null) {
            return $finish(['error'=>'Studio.psWaConflict']);
        }
        if (!$saved) {
            return $finish(['error'=>'Studio.psFailed']);
        }
        $toggles ??= $registry->getGlobalTriggerToggles();
        $fallback ??= $registry->getGlobalFallbackTemplate();
        $this->auditService->logEvent('controlplane_whatsapp_templates_updated', [
            'route' => '/controlplane/settings/whatsapp-templates',
            'method' => 'POST',
            'metadata' => [
                'section' => $section,
                'trigger_count' => count($catalog),
                'enabled_trigger_count' => array_sum($toggles),
                'fallback_name' => $fallback['name'],
                'language' => WhatsAppTemplateRegistryService::FORCED_LANGUAGE,
            ],
        ]);

        return $finish(['saved'=>$rollout ? 'Studio.psRolloutSaved' : 'Studio.psTemplatesSaved']);
    }

    /**
     * POST /controlplane/settings/platform
     */
    public function updatePlatform()
    {
        $rules = [
            'platform_name' => 'required|min_length[2]|max_length[100]',
            'platform_support_email' => 'permit_empty|valid_email|max_length[120]',
            'platform_support_phone' => 'permit_empty|max_length[40]',
            'platform_support_whatsapp_primary' => 'permit_empty|max_length[40]',
            'platform_support_whatsapp_secondary' => 'permit_empty|max_length[40]',
            'platform_support_website' => 'permit_empty|valid_url|max_length[200]',
        ];

        if ($failure = $this->saveSection('Profile', $rules, $values)) return $failure;

        $this->auditService->logEvent('controlplane_settings_platform_update', [
            'route' => '/controlplane/settings/platform',
            'method' => 'POST',
            'metadata' => [
                'platform_name' => $values['platform_name'],
            ],
        ]);

        return $this->result('Profile', ['saved'=>true]);
    }

    /**
     * POST /controlplane/settings/retention
     */
    public function updateRetention()
    {
        $rules = [
            'retention_mode' => 'required|in_list[latest,keep_last_n,keep_x_days]',
            'retention_last_n' => 'permit_empty|is_natural_no_zero',
            'retention_days' => 'permit_empty|is_natural_no_zero',
        ];

        if ($failure = $this->saveSection('Exports', $rules, $values)) return $failure;

        $this->auditService->logEvent('controlplane_settings_retention_update', [
            'route' => '/controlplane/settings/retention',
            'method' => 'POST',
            'metadata' => [
                'mode' => $values['retention_mode'],
                'retention_last_n' => $values['retention_last_n'],
                'retention_days' => $values['retention_days'],
            ],
        ]);

        return $this->result('Exports', ['saved'=>true]);
    }

    /**
     * POST /controlplane/settings/retention/prune
     */
    public function pruneExports()
    {
        if (!$this->request->isAJAX()) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Invalid request.',
            ]);
        }

        try {
            $retentionService = new RetentionService();
            $count = $retentionService->physicalCleanup();

            $this->auditService->logEvent('controlplane_settings_retention_prune', [
                'route' => '/controlplane/settings/retention/prune',
                'method' => 'POST',
                'metadata' => [
                    'deleted_count' => $count,
                ],
            ]);

            return $this->response->setJSON([
                'success' => true,
                'count' => $count,
                'message' => lang('Studio.psExportsPruned'),
            ]);
        } catch (\Throwable $e) {
            return $this->response->setJSON([
                'success' => false,
                'message' => lang('Studio.psFailed'),
            ]);
        }
    }

    /**
     * POST /controlplane/settings/audit-retention
     */
    public function updateAuditRetention()
    {
        $rules = [
            'control_plane_audit_retention_days' => 'required|is_natural_no_zero',
        ];

        if ($failure = $this->saveSection('Audits', $rules, $values)) return $failure;

        $this->auditService->logEvent('controlplane_settings_audit_retention_update', [
            'route' => '/controlplane/settings/audit-retention',
            'method' => 'POST',
            'metadata' => [
                'days' => $values['control_plane_audit_retention_days'],
            ],
        ]);

        return $this->result('Audits', ['saved'=>true]);
    }

    /**
     * POST /controlplane/settings/tenant-defaults
     */
    public function updateTenantDefaults()
    {
        $rules = [
            'default_timezone' => 'required',
            'default_date_format' => 'required|in_list[Y-m-d,m/d/Y,d/m/Y]',
            'default_time_format' => 'required|in_list[24,12]',
            'default_currency' => 'required|in_list[ILS,USD,JOD,EUR,GBP]',
            'default_currency_position' => 'required|in_list[before,after]',
            'default_appointment_duration' => 'required|integer|greater_than[0]|less_than[480]',
            'default_working_hours_start' => 'required|regex_match[/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/]',
            'default_working_hours_end' => 'required|regex_match[/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/]',
        ];

        $tab = $this->request->getPost('redirect_tab');
        if (!in_array($tab, ['system-preferences', 'working-hours'], true)) {
            return $this->result('Defaults', ['problem'=>'changed']);
        }
        $section = self::PAGES[$tab];
        if ($failure = $this->saveSection($section, $rules, $values)) return $failure;
        $current = $section === 'Hours' ? $this->settingsEditor('Defaults')['settings'] : $values;

        $this->auditService->logEvent('controlplane_settings_tenant_defaults_update', [
            'route' => '/controlplane/settings/tenant-defaults',
            'method' => 'POST',
            'metadata' => [
                'default_timezone' => $current['default_timezone'],
                'default_currency' => $current['default_currency'],
            ],
        ]);

        return $this->result($section, ['saved'=>true]);
    }

    /**
     * POST /controlplane/settings/audit-retention/prune
     */
    public function pruneAuditLogs()
    {
        if (!$this->request->isAJAX()) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Invalid request.',
            ]);
        }

        $days = (int) $this->settingsModel->getGlobalSetting('control_plane_audit_retention_days', 365);
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        $auditModel = new ControlPlaneAuditModel();
        $count = $auditModel->where('created_at <', $cutoff)->countAllResults();
        $auditModel->where('created_at <', $cutoff)->delete();

        $this->auditService->logEvent('controlplane_settings_audit_retention_prune', [
            'route' => '/controlplane/settings/audit-retention/prune',
            'method' => 'POST',
            'metadata' => [
                'deleted_count' => $count,
                'cutoff' => $cutoff,
            ],
        ]);

        return $this->response->setJSON([
            'success' => true,
            'count' => $count,
            'message' => lang('Studio.psAuditPruned'),
        ]);
    }

    /** A section is successful only when every setting from this form persists. */
    private function saveSection(string $section, array $rules, ?array &$values)
    {
        $defaults = Review::DEFAULTS[$section];
        $rules = array_intersect_key($rules, $defaults);
        $values = PlatformFormResult::fields($this->request, array_keys($rules));
        if ($section === 'Hours') {
            $days = $this->request->getPost('default_working_days') ?? [];
            $allowed = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
            $values['default_working_days'] = is_array($days)
                ? array_values(array_intersect(array_filter($days, 'is_string'), $allowed)) : [];
        }
        if (!$this->validateData($values, $rules)) {
            return $this->invalid($section, $values, array_keys($this->validator->getErrors()));
        }
        foreach ($defaults as $key => $default) {
            if (is_int($default)) {
                $values[$key] = (int) (($values[$key] ?? '') ?: $default);
            } elseif (is_string($default)) {
                $values[$key] = trim((string) ($values[$key] ?? ''));
            }
        }
        $problem = $this->write($section, function ($db) use ($section, $values) {
            if (!$this->settingsModel->usesConnection($db)) throw new \LogicException('Wrong settings connection.');
            $stored = $this->settingsModel->globalValues(array_keys(Review::DEFAULTS[$section]), true);
            RecordRevision::check($this->request->getPost('record_revision'), Review::revision($section, $stored));
            foreach ($values as $key => $value) {
                $type = is_array($value) ? 'json' : (is_int($value) ? 'number' : 'string');
                if (!$this->settingsModel->setGlobalSetting($key, $value, $type)) {
                    throw new \RuntimeException('Setting write failed.');
                }
            }
            return null;
        });
        return $problem ? $this->result($section, ['problem'=>$problem]) : null;
    }

    /** Only a successful commit may produce an audit event or a save confirmation. */
    private function write(string $section, callable $change): ?string
    {
        $db = db_connect();
        if ($db->transDepth !== 0 || !$db->transStatus()) return 'failed';
        $lock = null;
        try {
            if (isset(Review::DEFAULTS[$section])) {
                $lock = PlatformSettingsLock::acquire($db, $section);
                if (!$lock) return 'failed';
            }
            if (!$db->transBegin()) return 'failed';
            $problem = $change($db);
            if ($problem) return $problem;
            if (!$db->transStatus() || !$db->transCommit()) throw new \RuntimeException('Setting commit failed.');
            return null;
        } catch (RecordChanged) {
            return 'changed';
        } catch (PageNotFoundException $error) {
            throw $error;
        } catch (\Throwable $error) {
            log_message('error', 'PLATFORM_SETTINGS_SAVE_FAILED {type}', ['type'=>get_class($error)]);
            return 'failed';
        } finally {
            $finished = false;
            try {
                $finished = $db->transDepth !== 1 || $db->transRollback();
            } finally {
                // Closing also releases the lock. A query after close would open a new session.
                if ($finished) $lock?->release();
                else $db->close();
            }
        }
    }

    /**
     * GET /controlplane/email-templates
     */
    public function emailTemplates()
    {
        $this->auditService->logEvent('surface_get', [
            'route' => '/controlplane/email-templates'
        ]);

        $request = service('request');
        $statusFilter = strtolower(trim((string) ($request ? $request->getGet('status') : '')));
        $search = trim((string) ($request ? $request->getGet('q') : ''));
        $activeTemplateId = (int) ($request ? $request->getGet('template_id') : 0);

        $templateModel = new EmailTemplateModel();
        $templateQuery = $templateModel->orderBy('id', 'DESC');
        if (in_array($statusFilter, ['active', 'draft'], true)) {
            $templateQuery = $templateQuery->where('status', $statusFilter);
        }
        if ($search !== '') {
            $templateQuery = $templateQuery->groupStart()
                ->like('name', $search)
                ->orLike('slug', $search)
                ->orLike('subject', $search)
                ->groupEnd();
        }

        $templates = $templateQuery->findAll();
        $totalTemplates = $templateModel->countAllResults();
        $activeTemplates = (new EmailTemplateModel())->where('status', 'active')->countAllResults();
        $draftTemplates = (new EmailTemplateModel())->where('status', 'draft')->countAllResults();
        $activeTemplate = null;
        if ($activeTemplateId) {
            $activeTemplate = $templateModel->find($activeTemplateId);
        }

        return view('control_plane/email_templates', [
            'title' => lang('UI.cpTemplates'),
            'templates' => $templates,
            'activeTemplate' => $activeTemplate,
            'templateStats' => [
                'total' => $totalTemplates,
                'active' => $activeTemplates,
                'draft' => $draftTemplates,
                'filtered' => count($templates),
            ],
            'templateFilters' => [
                'status' => $statusFilter,
                'q' => $search,
            ],
        ]);
    }

    /**
     * POST /controlplane/settings/email-templates
     */
    public function storeEmailTemplate()
    {
        return $this->saveEmailTemplate(null);
    }

    public function updateEmailTemplate(int $id)
    {
        if ($id < 1) throw PageNotFoundException::forPageNotFound();
        return $this->saveEmailTemplate($id);
    }

    private function saveEmailTemplate(?int $id)
    {
        $editing = $id !== null;
        $section = $editing ? 'EditTemplate' : 'NewTemplate';
        $draft = PlatformFormResult::fields($this->request, Review::EMAIL);
        $values = array_map('trim', $draft);
        $invalid = [];
        foreach (['name', 'subject'] as $field) {
            if (($values[$field] ?? '') === '') $invalid[] = $field;
        }
        if ($invalid) return $this->invalid($section, $draft, $invalid, $id ?? 0);
        if (($values['slug'] ?? '') === '') {
            helper('text');
            $values['slug'] = url_title($values['name'], '-', true);
        }
        $values += ['body_html'=>'', 'body_text'=>''];
        if (!in_array($values['status'] ?? null, ['active', 'draft'], true)) $values['status'] = 'draft';

        $problem = $this->write($section, function ($db) use (&$id, $values) {
            $model = new EmailTemplateModel($db);
            if ($id !== null) {
                $current = $model->findForUpdate($id);
                if (!$current) throw PageNotFoundException::forPageNotFound();
                RecordRevision::check($this->request->getPost('record_revision'), Review::email($current));
            }
            $model->where('slug', $values['slug']);
            if ($id !== null) $model->where('id !=', $id);
            if ($model->first()) return 'duplicate';
            if ($id === null) {
                $id = (int) $model->insert($values);
                if ($id < 1) throw new \RuntimeException('Template insert failed.');
            } elseif (!$model->update($id, $values)) {
                throw new \RuntimeException('Template update failed.');
            }
            return null;
        });
        if ($problem === 'duplicate') return $this->invalid($section, $draft, ['slug'], $id ?? 0, $problem);
        if ($problem) return $this->result($section, ['problem'=>$problem], $editing ? $id : 0);

        $this->auditService->logEvent($editing ? 'email_template_update' : 'email_template_create', [
            'route' => '/controlplane/settings/email-templates' . ($editing ? '/' . $id : ''),
            'method' => 'POST',
            'metadata' => ['template_id' => $id, 'slug' => $values['slug']],
        ]);

        return $this->result('EditTemplate', ['saved'=>true], $id);
    }
}
