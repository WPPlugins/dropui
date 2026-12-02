<?php

namespace DropUI\Service;

class MailPoetConsent
{
    private const MARKETING_SOURCES = ['form', 'woocommerce_checkout', 'imported', 'administrator', 'api'];

    private function api(): ?object
    {
        if (!StoreService::WOO_MARKETING_CONSENTS_ENABLED ||
            get_option('dropui_mailpoet_sync_enabled') !== '1' || !class_exists('MailPoet\\API\\API')) {
            return null;
        }
        return \MailPoet\API\API::MP('v1');
    }

    private function listIds(object $api): array
    {
        // MailPoet's public getLists() contains normal lists, not its automatic
        // WordPress/WooCommerce customer segments.
        $lists = $api->getLists();
        $listIds = [];
        foreach ($lists as $list) {
            if (!isset($list['id']) || !ctype_digit((string) $list['id'])) {
                throw new \RuntimeException('Invalid MailPoet list.');
            }
            $listIds[(string) $list['id']] = true;
        }
        return $listIds;
    }

    private function subscriptions(array $subscriber, array $listIds): array
    {
        if (!is_string($subscriber['status'] ?? null) || !is_string($subscriber['email'] ?? null) ||
            !is_array($subscriber['subscriptions'] ?? null)) {
            throw new \RuntimeException('Incomplete MailPoet subscriber.');
        }
        $normalMembership = false;
        $active = [];
        $lastSubscribed = '';
        foreach ($subscriber['subscriptions'] as $membership) {
            if (!is_array($membership) || !isset($membership['segment_id'], $membership['status'])) {
                throw new \RuntimeException('Invalid MailPoet list membership.');
            }
            $id = (string) $membership['segment_id'];
            if (!isset($listIds[$id])) {
                continue;
            }
            $normalMembership = true;
            if ($membership['status'] === 'subscribed') {
                $active[] = (int) $id;
                $updated = $membership['updated_at'] ?? '';
                if (!is_string($updated) || $updated === '' || strtotime($updated . ' UTC') === false) {
                    $lastSubscribed = null;
                } elseif ($lastSubscribed !== null) {
                    $lastSubscribed = max($lastSubscribed, $updated);
                }
            } elseif ($membership['status'] !== 'unsubscribed') {
                throw new \RuntimeException('Unknown MailPoet list status.');
            }
        }
        $timestamp = $lastSubscribed ? strtotime($lastSubscribed . ' UTC') : false;
        return [$normalMembership, $active, $timestamp ?: null];
    }

    public function page(int $page, int $limit): array
    {
        $api = $this->api();
        if (!$api || !method_exists($api, 'getSubscribers') || !method_exists($api, 'getSubscribersCount')) {
            return ['enabled' => false, 'items' => [], 'has_more' => false, 'total_count' => 0];
        }
        $listIds = $this->listIds($api);
        $total = $api->getSubscribersCount();
        $subscribers = $api->getSubscribers([], $limit, ($page - 1) * $limit);
        if (!is_int($total) || $total < 0 || !is_array($subscribers)) {
            throw new \RuntimeException('Invalid MailPoet subscriber response.');
        }
        $items = [];
        foreach ($subscribers as $subscriber) {
            [$normalMembership, $subscribed, $lastSubscribed] = $this->subscriptions($subscriber, $listIds);
            $provenSource = in_array($subscriber['source'] ?? '', self::MARKETING_SOURCES, true);
            $status = 'unknown';
            if ($normalMembership && in_array($subscriber['status'], ['unsubscribed', 'bounced'], true)) {
                $status = 'unsubscribed';
            } elseif ($normalMembership && $subscriber['status'] === 'subscribed' && !$subscribed) {
                $status = 'unsubscribed';
            } elseif ($normalMembership && $subscriber['status'] === 'subscribed' && $subscribed && $provenSource) {
                $status = 'subscribed';
            } elseif (!in_array($subscriber['status'], ['subscribed', 'unsubscribed', 'bounced', 'unconfirmed', 'inactive'], true)) {
                throw new \RuntimeException('Unknown MailPoet subscriber status.');
            }
            $changed = $status === 'subscribed' && $lastSubscribed ? gmdate('c', $lastSubscribed) : null;
            $items[] = ['email' => $subscriber['email'], 'status' => $status, 'changed_at' => $changed];
        }
        return [
            'enabled' => true, 'items' => $items,
            'has_more' => $page * $limit < $total, 'total_count' => $total,
            'source_scope' => substr(hash('sha256', implode(',', array_keys($listIds))), 0, 32),
        ];
    }

    public function withdraw(string $email, int $expected, int $requested): bool
    {
        $api = $this->api();
        if (!$api || !method_exists($api, 'getSubscriber') || !method_exists($api, 'unsubscribeFromLists')) {
            return false;
        }
        $listIds = $this->listIds($api);
        $subscriber = $api->getSubscriber($email);
        [$normalMembership, $active, $lastSubscribed] = $this->subscriptions($subscriber, $listIds);
        if (strcasecmp($subscriber['email'], $email) !== 0 || !$normalMembership) {
            return false;
        }
        if (!$active || in_array($subscriber['status'], ['unsubscribed', 'bounced'], true)) {
            return true;
        }
        if ($subscriber['status'] !== 'subscribed' || !in_array($subscriber['source'] ?? '', self::MARKETING_SOURCES, true) ||
            $lastSubscribed !== $expected || $lastSubscribed > $requested) {
            return false;
        }
        $api->unsubscribeFromLists($email, $active);
        $updated = $api->getSubscriber($email);
        [, $remaining] = $this->subscriptions($updated, $listIds);
        return strcasecmp($updated['email'], $email) === 0 && !$remaining;
    }
}
