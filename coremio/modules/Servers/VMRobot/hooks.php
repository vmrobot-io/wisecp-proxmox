<?php

/** Register only; never make provider requests during ordinary page bootstrap. */
if (class_exists('\Hook')) {
    if (!defined('VMROBOT_CHECKOUT_HOOK_REGISTERED')) {
        define('VMROBOT_CHECKOUT_HOOK_REGISTERED', true);
        require_once __DIR__.'/src/Checkout.php';

        \Hook::add('filter:order.configure_data', 10, static function (array &$data, array $ctx): array {
            return \WISECP\Modules\Servers\VMRobot\Checkout::configure($data, $ctx);
        });
        \Hook::add('ui:client.configure.sections.after', 10, static fn(): string => \WISECP\Modules\Servers\VMRobot\Checkout::getHtml());
        \Hook::add('gate:order.item_configure', 10, static function (array $product, string $cycle, array $options): ?string {
            return \WISECP\Modules\Servers\VMRobot\Checkout::validate($product, $cycle, $options);
        });

        // Enrich cart display with OS and Hostname across all themes
        \Hook::add('filter:template.variables', 10, static function ($template, $data) {
            if (!is_array($data) || !class_exists('\\Cart')) {
                return $data;
            }
            $rawItems = \Cart::items();
            if (!is_array($rawItems) || empty($rawItems)) return $data;

            $itemLists = ['cart_items', 'items', 'order_items'];
            foreach ($itemLists as $ik) {
                if (!empty($data[$ik]) && is_array($data[$ik])) {
                    foreach ($data[$ik] as &$item) {
                        $key = $item['key'] ?? null;
                        if ($key !== null && isset($rawItems[$key])) {
                            \WISECP\Modules\Servers\VMRobot\Checkout::enhanceCartItem($item, $rawItems[$key]);
                        } else {
                            foreach ($rawItems as $rKey => $rItem) {
                                if ((int)($rItem['product_id'] ?? 0) === (int)($item['product_id'] ?? $item['id'] ?? 0)) {
                                    \WISECP\Modules\Servers\VMRobot\Checkout::enhanceCartItem($item, $rItem);
                                    break;
                                }
                            }
                        }
                    }
                    unset($item);
                }
            }
            if (!empty($data['cart']['items']) && is_array($data['cart']['items'])) {
                foreach ($data['cart']['items'] as &$item) {
                    $key = $item['key'] ?? null;
                    if ($key !== null && isset($rawItems[$key])) {
                        \WISECP\Modules\Servers\VMRobot\Checkout::enhanceCartItem($item, $rawItems[$key]);
                    }
                }
                unset($item);
            }
            return $data;
        });

        // Also enrich in order cart items filter
        \Hook::add('filter:order.cart_items', 10, static function (&$items): void {
            if (!is_array($items) || !class_exists('\\Cart')) return;
            $rawItems = \Cart::items();
            if (!is_array($rawItems) || empty($rawItems)) return;
            foreach ($items as &$item) {
                $key = $item['key'] ?? null;
                if ($key !== null && isset($rawItems[$key])) {
                    \WISECP\Modules\Servers\VMRobot\Checkout::enhanceCartItem($item, $rawItems[$key]);
                }
            }
            unset($item);
        });

        // Ensure service receives chosen template and hostname when created from an order
        \Hook::add('filter:service.build_options', 10, static function (&$service_data, $item, $product): void {
            try {
                $module = strtolower((string)($product['module'] ?? ''));
                $type = strtolower((string)($product['type'] ?? ''));
                if ($module !== 'vmrobot') return;

                $options = [];
                if (!empty($service_data['options'])) {
                    $options = is_string($service_data['options'])
                        ? (json_decode($service_data['options'], true) ?: [])
                        : (array)$service_data['options'];
                }

                $rawReqs = $item['requirements'] ?? [];
                foreach ($rawReqs as $r) {
                    $rid = (int)($r['requirement_id'] ?? $r['id'] ?? 0);
                    $val = trim((string)($r['value'] ?? $r['response'] ?? ''));
                    if ($val === '') continue;

                    $map = [];
                    if (!empty($r['module_co_names'])) {
                        $map = is_string($r['module_co_names'])
                            ? (json_decode($r['module_co_names'], true) ?: [])
                            : (array)$r['module_co_names'];
                    } elseif ($rid > 0 && class_exists('\\Products')) {
                        $reqDef = \Products::requirement($rid);
                        $map = json_decode((string)($reqDef['module_co_names'] ?? ''), true) ?: [];
                    }

                    $coName = $map['VMRobot'] ?? '';
                    if ($coName === 'template') {
                        $options['template_id'] = $val;
                    } elseif ($coName === 'hostname') {
                        $options['hostname'] = $val;
                        if (!empty($val)) {
                            $service_data['name'] = ($product['name'] ?? 'Server') . ' (' . $val . ')';
                        }
                    }
                }

                if (class_exists('\\Utility')) {
                    $service_data['options'] = \Utility::jencode($options);
                } else {
                    $service_data['options'] = json_encode($options);
                }
            } catch (\Throwable $e) {}
        });

    }

    \Hook::add('register:cronjobs', 1, static function (): void {
        if (!interface_exists('\WISECP\CronJobs\CronJobHandler') || !class_exists('\CronJobQueue')) return;
        require_once __DIR__ . '/src/ProvisioningPoll.php';
        \CronJobQueue::register(\WISECP\Modules\Servers\VMRobot\ProvisioningPoll::TYPE,
            \WISECP\Modules\Servers\VMRobot\ProvisioningPoll::class);
    });
}
