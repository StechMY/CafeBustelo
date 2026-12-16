<?php

return [
    'title' => '管理员操作日志',
    'time' => '操作时间',
    'subject' => '操作对象',
    'event' => '操作',
    'changes' => '变更内容（原值 → 新值）',
    'hidden' => '值已隐藏',
    'events' => [
        'created' => '新增',
        'updated' => '修改',
        'deleted' => '删除',
        'restored' => '恢复',
        'forceDeleted' => '永久删除',
    ],
    'price_warning' => '产品价格变动超过 50%',
    'price_details' => '请核对 :code 的价格和位数。原价 :currency :old，修改后 :currency :new。确定保存吗？',
    'confirm_price' => '确认改价并保存',
    'price_changed' => '价格已变动，本次未保存。请重新核对价格。',
];
