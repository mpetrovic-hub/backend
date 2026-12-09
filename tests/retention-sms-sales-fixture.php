<?php

/** Local historical records only: no controller, HTTP callback or external side effect. */
function sms_sales_fixture_sale(array $original, int $number, string $created): int
{
    global $wpdb;
    $reference = 'sms-sales-fixture-' . $number;
    $external = 'sms-sales-report-' . $number;
    $mo = ['provider'=>'nth', 'event_type'=>'mo_callback', 'direction'=>'inbound',
        'service_key'=>$original['service_key'], 'dedupe_key'=>'sms-sales-mo-' . $number,
        'message_text'=>'PLAY ' . $original['visible_token']];
    $flow = ['id'=>$number, 'mo_event_id'=>$number, 'service_key'=>$original['service_key'],
        'sale_reference'=>$reference, 'flow_reference'=>'sms-sales-flow-' . $number, 'keyword'=>'PLAY',
        'meta_json'=>json_encode(['initial_event'=>$mo], JSON_THROW_ON_ERROR)];
    $context = ['transaction'=>$flow, 'report_event'=>['provider'=>'nth', 'event_type'=>'notification_callback',
        'direction'=>'inbound', 'service_key'=>$original['service_key'], 'external_message_id'=>$external,
        'is_terminal'=>true, 'is_success'=>true]];
    if (!$wpdb->insert($wpdb->prefix . 'kiwi_sales', ['created_at'=>$created, 'updated_at'=>$created,
        'provider_key'=>'nth', 'service_key'=>$original['service_key'], 'sale_type'=>'premium_sms_one_off',
        'status'=>'completed', 'sale_reference'=>$reference, 'external_sale_id'=>$external,
        'external_transaction_id'=>$flow['flow_reference'], 'context_json'=>json_encode($context, JSON_THROW_ON_ERROR)])) {
        throw new RuntimeException('sms_sales_fixture_insert_failed');
    }
    return (int)$wpdb->insert_id;
}
