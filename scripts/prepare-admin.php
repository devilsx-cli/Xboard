<?php
// The upstream submodule ships compiled assets only. Apply reviewed integration points
// before serving its entry, and fail the build if an upstream change needs review.
$root = dirname(__DIR__);
$dir = $argv[1] ?? "$root/public/assets/admin";
$manifest = json_decode(file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
$file = $manifest['index.html']['file'];
$bundle = file_get_contents("$dir/$file");
$changes = [
    'children:"有效期内用户"}),Q.jsx("p",{className:"text-xs text-muted-foreground",children:"当前仍在有效期内的活跃用户"' =>
        'children:"有效用户"}),Q.jsx("p",{className:"text-xs text-muted-foreground",children:"周期套餐按到期时间统计。无到期日的用户须有正额度，且已用流量低于 99%。此统计不影响剩余流量使用。"',
    'children:["活跃率：",i,"%"]' => 'children:["有效占比 ",i,"%"]',
    'Q.jsx(u8t,{refetch:t}),Q.jsx(u8e,{placeholder:i("filter.email_search")' =>
        'Q.jsx(u8t,{refetch:t}),Q.jsx(OperationsDynamicMonitor,{}),Q.jsx(u8e,{placeholder:i("filter.email_search")',
    'custom_outbounds:gy(hy()).default([]),custom_routes:gy(hy()).default([])' =>
        'dynamic_limit:hy().nullable().optional(),custom_outbounds:gy(hy()).default([]),custom_routes:gy(hy()).default([])',
    'Q.jsx($y,{control:x.control,name:"rate_time_enable"' =>
        'Q.jsx(OperationsDynamicLimit,{form:x}),Q.jsx($y,{control:x.control,name:"rate_time_enable"',
    '[o,a]=H.useState([{id:"status",value:"0"}]),[l,c]' =>
        '[o,a]=H.useState([{id:"status",value:"0"}]),[ticketEmail,setTicketEmail]=H.useState(""),[l,c]',
    'queryKey:["ticketList",d,o,l],queryFn:()=>bT({pageSize:d.pageSize,current:d.pageIndex+1,filter:o,sort:l})' =>
        'queryKey:["ticketList",d,o,l,ticketEmail],queryFn:()=>bT({pageSize:d.pageSize,current:d.pageIndex+1,filter:o,sort:l,email:ticketEmail})',
    'Q.jsx(Q8t,{table:w,refetch:v})' =>
        'Q.jsx(OperationsTicketSearch,{email:ticketEmail,onSearch:value=>{setTicketEmail(value);a(filters=>filters.filter(item=>item.id!=="status"));u(page=>({...page,pageIndex:0}));}}),Q.jsx(Q8t,{table:w,refetch:v})',
    'defaultValue:e.getColumn("status")?.getFilterValue(),onValueChange:t=>e.getColumn("status")?.setFilterValue(t),children:Q.jsxs(sw,{className:"grid w-full grid-cols-2",children:[Q.jsx(ow,{value:"0",children:t("status.processing")})' =>
        'value:e.getColumn("status")?.getFilterValue()??"all",onValueChange:t=>e.getColumn("status")?.setFilterValue(t==="all"?undefined:t),children:Q.jsxs(sw,{className:"grid w-full grid-cols-3",children:[Q.jsx(ow,{value:"all",children:"全部"}),Q.jsx(ow,{value:"0",children:t("status.processing")})',
    'onKeyDown:e=>{"Enter"!==e.key||e.shiftKey||(e.preventDefault(),B())}' =>
        'onKeyDown:e=>{if(!d&&!e.nativeEvent.isComposing&&e.keyCode!==229&&e.key==="Enter"&&!e.shiftKey){e.preventDefault();B()}}',
    'drawerClassName:"h-[92vh] max-h-[92vh] gap-0 overflow-hidden p-0"' =>
        'drawerClassName:"ops-ticket-drawer h-[92vh] max-h-[92vh] gap-0 overflow-hidden p-0"',
    'Q.jsx(Z8t,{data:h?.data||[],rowCount:h?.total??0,sorting:a,setSorting:l,columnVisibility:i,setColumnVisibility:r,rowSelection:t,setRowSelection:n,columnFilters:s,setColumnFilters:o,pagination:c' =>
        'Q.jsx(Z8t,{data:h?.data||[],rowCount:h?.total??0,sorting:a,setSorting:update=>{l(update);d(page=>({...page,pageIndex:0}))},columnVisibility:i,setColumnVisibility:r,rowSelection:t,setRowSelection:n,columnFilters:s,setColumnFilters:update=>{o(update);n({});d(page=>({...page,pageIndex:0}))},pagination:c',
    'mobileGridFields:["online_count","transfer_enable","used_traffic","expired_at"]' =>
        'mobileGridFields:["online_count","transfer_enable","total_used","expired_at"]',
    'onClick:()=>{g([]),m(!1)},children:i("filter.sheet.reset")' =>
        'onClick:()=>{e.setColumnFilters([]);g([]);m(!1)},children:i("filter.sheet.reset")',
    'const t=h.filter(e=>e.field&&e.operator&&""!==e.value).map(e=>{const t=C.find(t=>t.value===e.field);let n=e.value;return"contains"===e.operator?{id:e.field,value:n}:("date"===t?.type&&n instanceof Date&&(n=Math.floor(n.getTime()/1e3)),"boolean"===t?.type&&(n=n?1:0),{id:e.field,value:`${e.operator}:${n}`})});e.setColumnFilters(t)' =>
        'e.setColumnFilters(operationsUserFilters(h,C))',
    'value:"GB"===r.unit?(s=e.value||0,s/1073741824):e.value,onChange:e=>{const n=Number(e.target.value);S(t,"value","GB"===r.unit?(e=>1024*e*1024*1024)(n):n)}' =>
        'value:"GB"===r.unit&&e.value!==""?e.value/1073741824:e.value,onChange:e=>{const raw=e.target.value;S(t,"value",raw===""?"":Number(raw)*("GB"===r.unit?1073741824:1))}',
    'className:"flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between",children:[Q.jsxs("div",{className:"flex items-center gap-2",children:[Q.jsx(u8t' =>
        'className:"ops-user-tools flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between",children:[Q.jsxs("div",{className:"flex items-center gap-2",children:[Q.jsx(u8t',
    'className:"w-full sm:w-[540px]",children:[Q.jsxs(b3t,{children:[Q.jsx(x3t,{children:i("filter.sheet.title")' =>
        'className:"ops-filter-sheet w-full sm:w-[540px]",children:[Q.jsxs(b3t,{children:[Q.jsx(x3t,{children:i("filter.sheet.title")',
    'className:"h-[calc(100vh-280px)] ",children:Q.jsx("div",{className:"space-y-4",children:h.map' =>
        'className:"ops-conditions h-[calc(100vh-280px)]",children:Q.jsx("div",{className:"space-y-4",children:h.map',
    'toolbar:Q.jsx(_6t,{table:m,refetch:h})' =>
        'toolbar:Q.jsxs("div",{children:[Q.jsx(_6t,{table:m,refetch:h}),Q.jsx(OperationsReceipts,{})]})',
    'Q.jsx($y,{control:o.control,name:"ticket_must_wait_reply"' =>
        'Q.jsx(OperationsLimit,{form:o,name:"ticket_daily_limit",label:"每人 24 小时新建工单上限",help:"关闭后重新创建仍计数，0 表示不限。",integer:true}),Q.jsx($y,{control:o.control,name:"ticket_must_wait_reply"',
    'Q.jsx($y,{control:o.control,name:"invite_gen_limit"' =>
        'Q.jsx(OperationsLimit,{form:o,name:"commission_order_cap",label:"单笔佣金上限",help:"整单应返佣金超过此金额时取消该笔返利，0 表示不限。"}),Q.jsx(OperationsLimit,{form:o,name:"commission_buyer_cap",label:"每位被邀请用户累计返佣上限",help:"按买家汇总各级历史已结算佣金，最后一笔最多返还剩余额度。0 表示不限。"}),Q.jsx($y,{control:o.control,name:"invite_gen_limit"',
];

foreach ($changes as $from => $to) {
    if (substr_count($bundle, $from) !== 1) {
        throw new RuntimeException('后台版本变化，请复核接入位置 ' . substr($from, 0, 90));
    }
    $bundle = str_replace($from, $to, $bundle);
}
$components = file_get_contents("$root/resources/admin/operations.js");
if ($components === false) {
    throw new RuntimeException('无法读取后台组件');
}
$bundle .= "\n" . $components;
$output = substr($file, 0, -3) . '-ops-' . substr(hash('sha256', $bundle), 0, 16) . '.js';

function writeAsset(string $path, string $content): void
{
    $temp = tempnam(dirname($path), 'ops-');
    try {
        if (file_put_contents($temp, $content) !== strlen($content) || !chmod($temp, 0644) || !rename($temp, $path)) {
            throw new RuntimeException("无法写入 $path");
        }
    } finally {
        if (file_exists($temp)) unlink($temp);
    }
}

if (!is_file("$dir/$output")) writeAsset("$dir/$output", $bundle);
writeAsset("$dir/operations.json", json_encode(['source' => $file, 'file' => $output], JSON_THROW_ON_ERROR));
echo "后台组件已生成 $output\n";
