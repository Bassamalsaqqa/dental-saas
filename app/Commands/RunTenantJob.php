<?php

namespace App\Commands;

use App\Libraries\ClinicCommandOptions;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class RunTenantJob extends BaseCommand
{
    protected $group       = 'SaaS';
    protected $name        = 'tenant:run-job';
    protected $description = 'Runs a tenant-aware background job.';
    protected $usage       = 'tenant:run-job [job_name] --clinic-id [id]';
    protected $arguments   = [
        'job_name'  => 'The name of the job to run (e.g. ExportReportsJob)',
    ];
    protected $options     = [
        '--clinic-id'  => 'REQUIRED: The ID of the clinic context',
        '--start-date' => 'Optional start date for reports',
        '--end-date'   => 'Optional end date for reports'
    ];

    public function run(array $params)
    {
        $jobName = $params[0] ?? 'UnknownJob';
        unset($params[0]);
        $overrides = array_intersect_key($params, array_flip(['user-id', 'user', 'acting-user', 'member-id']));
        $options = ClinicCommandOptions::parse(array_diff_key($params, $overrides), $this->options);
        $clinicId = $options['clinic-id'] ?? null;

        // Record refusals too, without assigning ambiguous input to a clinic.
        $auditModel = new \App\Models\JobAuditModel();
        $auditId = $auditModel->startAudit($jobName, $clinicId);
        if ($overrides || $clinicId === null) {
            $error = $overrides
                ? 'REJECTED: Per-user overrides are not allowed for tenant jobs.'
                : 'Invalid job options. Supply one positive --clinic-id.';
            CLI::error($error);
            $auditModel->finishAudit($auditId, 'fail', $error);
            return EXIT_ERROR;
        }

        $className = "\\App\\Jobs\\" . $jobName;
        if (!class_exists($className)) {
            $error = "Job class {$className} not found.";
            CLI::error($error);
            $auditModel->finishAudit($auditId, 'fail', $error);
            return EXIT_ERROR;
        }

        try {
            CLI::write("Initializing job {$jobName} for Clinic ID: {$clinicId}...");
            
            /** @var \App\Libraries\TenantJob $job */
            $job = new $className((int)$clinicId);
            
            $jobParams = [
                'start_date' => $options['start-date'] ?? null,
                'end_date'   => $options['end-date'] ?? null
            ];

            CLI::write("Running job...");
            $result = $job->run($jobParams);

            CLI::write("Job completed successfully.", 'green');
            
            $attachmentIds = [];
            if (isset($result['id'])) {
                $attachmentIds[] = $result['id'];
                CLI::write("Attachment created with ID: " . $result['id']);
            }

            $auditModel->finishAudit($auditId, 'success', null, $attachmentIds);

        } catch (\Exception $e) {
            CLI::error("Job failed: " . $e->getMessage());
            $auditModel->finishAudit($auditId, 'fail', $e->getMessage());
            log_message('error', 'CLI_TENANT_JOB_FAILED');
            return EXIT_ERROR;
        }
    }
}
