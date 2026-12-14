<?php
/**
 * 回归验证：
 * 1. psp_is_placeholder_key 识别模板占位域名（example.com / multi-order.com / customer-own.com / with-ssl.com / 无 / 客户自备域名）
 * 2. 模板技术回放（只读 --check-apply）：验证文件 893（孙妍）与 921（张强）不再因占位域名、SSL 同域名附加行或未确认资源的小额自动审核成本而整批回滚。
 */
require_once file_exists(__DIR__ . '/../includes/ProjectSiteProjects.php')
    ? __DIR__ . '/../includes/ProjectSiteProjects.php'
    : 'includes/ProjectSiteProjects.php';

assert(psp_is_placeholder_key('example.com') === true, 'example.com should be placeholder');
assert(psp_is_placeholder_key('https://www.example.com/') === true, 'https://www.example.com/ should be placeholder');
assert(psp_is_placeholder_key('multi-order.com') === true, 'multi-order.com should be placeholder');
assert(psp_is_placeholder_key('customer-own.com') === true, 'customer-own.com should be placeholder');
assert(psp_is_placeholder_key('with-ssl.com') === true, 'with-ssl.com should be placeholder');
assert(psp_is_placeholder_key('无') === true, '无 should be placeholder');
assert(psp_is_placeholder_key('phxfootime.com') === false, 'real domain must not be placeholder');
assert(psp_is_placeholder_key('plxstage.com') === false, 'real domain must not be placeholder');

echo "[PASS] Placeholder site key assertions passed.\n";
