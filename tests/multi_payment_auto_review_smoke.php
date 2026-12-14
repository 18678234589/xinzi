<?php
/**
 * 回归验证：
 * 1. 网站模板已完成但尚无实收记录（已发货 / 交易成功 / 非店铺对公微信）应计入预计分成（ps_forecast_unshipped = false），
 *    未完成、交易关闭、待发货仍排除（true）。
 */
require_once file_exists(__DIR__ . '/../includes/ProjectMiniappDelivery.php')
    ? __DIR__ . '/../includes/ProjectMiniappDelivery.php'
    : 'includes/ProjectMiniappDelivery.php';

$base = ['project_type' => '网站模板', 'contract_amount' => 750, 'receipt_amount' => 0, 'refund_amount' => 0, 'delivery_status' => 'finished'];

assert(ps_forecast_unshipped($base, ['trade_status' => '交易成功']) === false, 'finished + 交易成功 should count in forecast');
assert(ps_forecast_unshipped($base, ['trade_status' => '卖家已发货，等待买家确认']) === false, 'finished + 已发货 should count in forecast');
assert(ps_forecast_unshipped($base, ['trade_status' => '']) === false, 'finished + non-shop empty status should count in forecast');
assert(ps_forecast_unshipped($base, ['trade_status' => '等待卖家发货']) === true, 'finished + 等待卖家发货 must not count');
assert(ps_forecast_unshipped($base, ['trade_status' => '交易关闭']) === true, 'finished + 交易关闭 must not count');
assert(ps_forecast_unshipped(array_merge($base, ['delivery_status' => 'unfinished']), ['trade_status' => '交易成功']) === true, 'unfinished website order must not count');

echo "[PASS] Website template forecast & multi-payment unit checks passed.\n";
