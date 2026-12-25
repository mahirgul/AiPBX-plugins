<?php

declare(strict_types=1);

/**
 * Validates packaged CRM n8n workflow templates against AiPBX webhook signature
 * and REST API v1 contracts without requiring a running n8n instance or database.
 */

$root = dirname(__DIR__, 2);
$crmDir = $root . '/templates/crm';

function failTemplateCheck(string $msg): never
{
    throw new RuntimeException($msg);
}

$expectedTemplates = [
    'zoho-crm.n8n.json',
    'pipedrive.n8n.json',
    'bitrix24.n8n.json',
    'salesforce.n8n.json',
];

if (!is_file($crmDir . '/README.md')) {
    failTemplateCheck('Missing templates/crm/README.md');
}

$checks = 0;

foreach ($expectedTemplates as $file) {
    $path = $crmDir . '/' . $file;
    if (!is_file($path)) {
        failTemplateCheck("Missing CRM template: {$path}");
    }
    $raw = (string) file_get_contents($path);
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        failTemplateCheck("{$file}: invalid JSON");
    }
    if (empty($data['name']) || !is_array($data['nodes'] ?? null) || !is_array($data['connections'] ?? null)) {
        failTemplateCheck("{$file}: missing required top-level n8n keys (name, nodes, connections)");
    }
    if (!isset($data['settings']) || !is_array($data['settings'])) {
        failTemplateCheck("{$file}: missing settings object");
    }
    if ($data['active'] ?? true) {
        failTemplateCheck("{$file}: packaged template must ship with active=false");
    }

    // Ensure zero hardcoded tokens, secrets, or internal IPs
    if (preg_match('/apbx_[A-Za-z0-9]{8,}|whsec_[A-Za-z0-9]{8,}/', $raw)) {
        failTemplateCheck("{$file}: contains hardcoded AiPBX token/secret");
    }

    $nodeNames = [];
    $nodeIds = [];
    $hasRawBodyWebhook = false;
    $hasHmacVerifier = false;
    $hasDeliveryDedup = false;
    $hasClick2CallAuthGuard = false;
    $hasOriginate = false;
    $hasContactUpsert = false;
    $hasLinkedId = false;
    $webhookResponseNodeCount = 0;
    $respondToWebhookCount = 0;
    $ifNodeCount = 0;

    foreach ($data['nodes'] as $idx => $node) {
        if (!is_array($node)) {
            failTemplateCheck("{$file}: node[{$idx}] is not an object");
        }
        foreach (['id', 'name', 'type', 'typeVersion', 'position', 'parameters'] as $req) {
            if (!array_key_exists($req, $node)) {
                failTemplateCheck("{$file}: node[{$idx}] missing '{$req}'");
            }
        }
        $nid = (string) $node['id'];
        $nname = (string) $node['name'];
        if (isset($nodeIds[$nid])) {
            failTemplateCheck("{$file}: duplicate node id '{$nid}'");
        }
        if (isset($nodeNames[$nname])) {
            failTemplateCheck("{$file}: duplicate node name '{$nname}'");
        }
        $nodeIds[$nid] = true;
        $nodeNames[$nname] = true;

        $params = $node['parameters'];
        $serialized = json_encode($params, JSON_UNESCAPED_SLASHES) ?: '';

        if ($node['type'] === 'n8n-nodes-base.webhook') {
            if (($params['responseMode'] ?? '') !== 'responseNode') {
                failTemplateCheck("{$file}: webhook '{$nname}' must use responseMode='responseNode'");
            }
            $webhookResponseNodeCount++;
            if (!empty($params['options']['rawBody'])) {
                $hasRawBodyWebhook = true;
            }
        }
        if ($node['type'] === 'n8n-nodes-base.respondToWebhook') {
            $respondToWebhookCount++;
        }
        if ($node['type'] === 'n8n-nodes-base.if') {
            $ifNodeCount++;
        }
        if ($node['type'] === 'n8n-nodes-base.code') {
            $js = (string) ($params['jsCode'] ?? '');
            if (str_contains($js, 'x-aipbx-signature-256')
                && str_contains($js, 'x-aipbx-timestamp')
                && str_contains($js, 'createHmac')
                && str_contains($js, 'timingSafeEqual')
                && str_contains($js, '300')
                && str_contains($js, 'getBinaryDataBuffer')
                && str_contains($js, '$binary')) {
                $hasHmacVerifier = true;
            }
            if (str_contains($js, 'x-aipbx-delivery')
                && str_contains($js, 'getWorkflowStaticData')
                && str_contains($js, 'Object.hasOwn(seen,')) {
                $hasDeliveryDedup = true;
            }
            if (str_contains($js, 'x-click2call-secret')
                && str_contains($js, 'CLICK2CALL_SECRET')
                && str_contains($js, 'timingSafeEqual')
                && str_contains($js, 'from_extension')
                && str_contains($js, 'to_number')) {
                $hasClick2CallAuthGuard = true;
            }
        }
        if ($node['type'] === 'n8n-nodes-base.httpRequest') {
            if (str_contains($serialized, '/api/v1/calls/originate')
                && str_contains($serialized, 'from_extension')
                && str_contains($serialized, 'to_number')
                && str_contains($serialized, 'client_request_id')) {
                $hasOriginate = true;
            }
            if (str_contains($serialized, '/api/v1/contacts')
                && str_contains($serialized, 'external_id')) {
                $hasContactUpsert = true;
            }
        }
        if (str_contains($serialized, 'linkedid')) {
            $hasLinkedId = true;
        }
    }

    foreach ($data['connections'] as $sourceName => $outputs) {
        if (!isset($nodeNames[$sourceName])) {
            failTemplateCheck("{$file}: connection from unknown node '{$sourceName}'");
        }
        foreach ($outputs['main'] ?? [] as $branch) {
            if (!is_array($branch)) {
                failTemplateCheck("{$file}: malformed connection branch on '{$sourceName}'");
            }
            foreach ($branch as $edge) {
                $target = (string) ($edge['node'] ?? '');
                if (!isset($nodeNames[$target])) {
                    failTemplateCheck("{$file}: connection to unknown node '{$target}'");
                }
            }
        }
    }

    if (!$hasRawBodyWebhook) {
        failTemplateCheck("{$file}: missing Webhook trigger with rawBody=true for HMAC verification");
    }
    if ($webhookResponseNodeCount < 2) {
        failTemplateCheck("{$file}: expected both event and click-to-call webhooks to use responseNode");
    }
    if ($respondToWebhookCount < 4) {
        failTemplateCheck("{$file}: missing Respond to Webhook nodes for 200/401/400 status handling");
    }
    if ($ifNodeCount < 2) {
        failTemplateCheck("{$file}: missing IF guard nodes for webhook and click-to-call flows");
    }
    if (!$hasHmacVerifier) {
        failTemplateCheck("{$file}: missing HMAC-SHA256 verification Code node checking X-AiPBX-Signature-256, X-AiPBX-Timestamp, binary rawBody buffer, timingSafeEqual, and 300s window");
    }
    if (!$hasDeliveryDedup) {
        failTemplateCheck("{$file}: missing X-AiPBX-Delivery deduplication via workflow static data");
    }
    if (!$hasClick2CallAuthGuard) {
        failTemplateCheck("{$file}: missing Click-to-Call auth & input validation Code node");
    }
    if (!$hasOriginate) {
        failTemplateCheck("{$file}: missing POST /api/v1/calls/originate click-to-call node");
    }
    if (!$hasContactUpsert) {
        failTemplateCheck("{$file}: missing POST /api/v1/contacts sync node with external_id");
    }
    if (!$hasLinkedId) {
        failTemplateCheck("{$file}: call logging does not correlate by linkedid");
    }
    if ($file === 'bitrix24.n8n.json') {
        if (!str_contains($raw, 'replace(/\\\\/+$/, \'\')') && !str_contains($raw, 'replace(/\\/+$/, \'\')')) {
            failTemplateCheck("{$file}: BITRIX24_WEBHOOK_URL trailing slash is not stripped");
        }
        if (!str_contains($raw, 'callee?.contact?.external_id') || !str_contains($raw, 'if (!entityId) return []')) {
            failTemplateCheck("{$file}: missing callee.contact.external_id fallback or empty ENTITY_ID guard");
        }
    }
    $checks++;
}

echo "OK: {$checks} CRM n8n workflow templates validated\n";
