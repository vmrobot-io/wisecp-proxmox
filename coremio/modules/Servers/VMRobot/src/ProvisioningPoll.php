<?php

namespace WISECP\Modules\Servers\VMRobot;

final class ProvisioningPoll implements \WISECP\CronJobs\CronJobHandler
{
    public const TYPE = 'vmrobot.provisioning.execute';
    public const MAX_ATTEMPTS = 3;
    public const MAX_RUNTIME = 60;

    public function handle(array $payload, array $job): bool|array
    {
        $id = (int)($payload['service_id'] ?? 0);
        if ($id <= 0) throw new \InvalidArgumentException('VMRobot service ID is required.');
        $service = \Services::get($id);
        if (($service['module'] ?? '') !== 'VMRobot' || !in_array($service['status'] ?? '', ['inprocess','active'], true)) {
            return ['success' => true, 'status' => 'cancelled', 'result' => ['reason' => 'no-pending-service']];
        }
        $module = \Services::instance_module($service);
        if (!$module instanceof \WISECP\Modules\Servers\VMRobot) throw new \RuntimeException('VMRobot module cannot be loaded.');
        $result = $module->synchronizeProvisioning();
        return ['success' => true, 'result' => ['service_id' => $id, 'complete' => $result['complete'], 'changed' => $result['changed']]];
    }
}
