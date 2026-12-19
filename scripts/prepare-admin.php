<?php
// The upstream submodule ships compiled assets only. Apply reviewed integration points
// before serving its entry, and fail the build if an upstream change needs review.
$root = dirname(__DIR__);
$dir = $argv[1] ?? "$root/public/assets/admin";
$manifest = json_decode(file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
$file = $manifest['index.html']['file'];
$bundle = file_get_contents("$dir/$file");
$changes = [
    // Keep Vaul's platform-specific lock and unlock functions. The shared hook
    // handles unmounts too, including history navigation with a drawer open.
    'z.useEffect(()=>{!n&&i&&(e?(!window.matchMedia("(display-mode: standalone)").matches&&c(),t||window.setTimeout(()=>{d()},500)):d())},[e,i,o,t,n,c,d]),{restorePositionSetting:d}' =>
        'useOperationsDrawerLock(e&&i&&!n&&!s,t,c,d)',
    'height:document.body.style.height,right:"unset"};const{scrollX:e,innerHeight:t}=window' =>
        'height:document.body.style.height,right:document.body.style.right};const savedPosition=Zet,{scrollX:e,innerHeight:t}=window',
    'const e=t-window.innerHeight;e&&l.current>=t&&(document.body.style.top=' =>
        'const e=t-window.innerHeight;Zet===savedPosition&&e&&l.current>=t&&(document.body.style.top=',
    'r&&o!==window.location.href?a(window.location.href):window.scrollTo(t,e)}),Zet=null' =>
        'r&&o!==window.location.href?a(window.location.href):Zet===null&&o===window.location.href&&window.scrollTo(t,e)}),Zet=null',
    // Forms with a custom drawer layout (including tickets) own their scroll area.
    'Q.jsx(stt,{className:Im("flex max-h-[90vh] flex-col",t),children:n}):Q.jsx(pet,' =>
        'Q.jsx(stt,{className:Im("flex max-h-[90vh] flex-col",t),children:t?n:Q.jsx("div",{className:"ops-drawer-scroll","data-vaul-no-drag":"",children:n})}):Q.jsx(pet,',
    'to:`/user/manage?email=${r.user.email}`' => 'to:operationsUserLink(r.user.email)',
    'to:`/user/manage?email=${r.invite_user.email}`' => 'to:operationsUserLink(r.invite_user.email)',
    'to:`/user/manage?email=${i.invite_user.email}`' => 'to:operationsUserLink(i.invite_user.email)',
    // A hovered account and the auto-focused expiry field can open two
    // tooltips above the dialog. Keep focus on the details until dismissed.
    'function O8t({user:e,t:t}){const[n,i]=z.useState(!1),' =>
        'function O8t({user:e,t:t}){const[accountLayer,setAccountLayer]=z.useState(null),[n,i]=z.useState(!1),',
    'Q.jsxs(Yot,{children:[Q.jsx(Xot,{asChild:!0,children:Q.jsxs("div",{className:"group flex items-center gap-2.5",onMouseEnter:' =>
        'Q.jsxs(Yot,{open:accountLayer==="status",onOpenChange:open=>setAccountLayer(layer=>layer==="details"?layer:open?"status":null),children:[Q.jsx(Xot,{asChild:!0,children:Q.jsxs("div",{className:"group flex items-center gap-2.5",onMouseEnter:',
    'Q.jsx(R8t,{user:e,trigger:' =>
        'Q.jsx(R8t,{user:e,onOpenChange:open=>setAccountLayer(open?"details":null),trigger:',
    'function R8t({user:e,trigger:t})' => 'function R8t({user:e,trigger:t,onOpenChange})',
    'Q.jsxs(htt,{children:[Q.jsx(gtt,{asChild:!0,children:t}),Q.jsxs(ptt,{className:"max-w-xl",children:' =>
        'Q.jsxs(htt,{onOpenChange,children:[Q.jsx(gtt,{asChild:!0,children:t}),Q.jsxs(ptt,{className:"max-w-xl",onOpenAutoFocus:event=>{event.preventDefault();event.currentTarget.focus({preventScroll:true})},children:',
    // Initialize from the route before the first fetch. Key the tables by
    // navigation so a second account cannot inherit filters or selected rows.
    'Q.jsx(G8t,{})' => 'Q.jsx(G8t,{},ig().key)',
    'Q.jsx(E6t,{})' => 'Q.jsx(E6t,{},ig().key)',
    '[s,o]=H.useState([]),[a,l]=H.useState([]),[c,d]=H.useState({pageIndex:0,pageSize:20});H.useEffect(()=>{const t=e.get("email");t&&o(e=>e.some(e=>"email"===e.id)?e:[...e,{id:"email",value:t}])},[e]);' =>
        '[s,o]=H.useState(()=>{const t=e.get("email");return t?[{id:"email",value:t.includes("@")?"eq:"+t:t}]:[]}),[a,l]=H.useState([]),[c,d]=H.useState({pageIndex:0,pageSize:20});',
    'value:e.getColumn("email")?.getFilterValue()??"",onChange:t=>e.getColumn("email")?.setFilterValue(t.target.value)' =>
        'value:String(e.getColumn("email")?.getFilterValue()??"").replace(/^eq:/,""),onChange:t=>e.getColumn("email")?.setFilterValue(t.target.value)',
    '[o,a]=H.useState([]),[l,c]=H.useState([]),[d,u]=H.useState({pageIndex:0,pageSize:20});H.useEffect(()=>{const e=Object.entries({user_id:"string",order_id:"string",commission_status:"number",status:"number",commission_balance:"string"}).map(([e,n])=>{const i=t.get(e);return i?{id:e,value:"number"===n?parseInt(i):i}:null}).filter(Boolean);e.length>0&&a(e)},[t]);' =>
        '[o,a]=H.useState(()=>operationsOrderFilters(t)),[l,c]=H.useState([]),[d,u]=H.useState({pageIndex:0,pageSize:20});',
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
    'renew_order_event_id:yy().nullable().default(0),' =>
        'renew_order_event_id:yy().nullable().default(0),advance_cycle_enable:uy().default(!1),advance_cycle_percent:yy().default(100),',
    'renew_order_event_id:0,change_order_event_id:0' =>
        'renew_order_event_id:0,advance_cycle_enable:!1,advance_cycle_percent:100,change_order_event_id:0',
    'Q.jsx(Lzt,{value:"1",children:e("subscribe.renew_order_event.options.reset_traffic")})' =>
        'Q.jsx(Lzt,{value:"1",children:e("subscribe.renew_order_event.options.reset_traffic")}),Q.jsx(Lzt,{value:"2",children:"用户自主选择"})',
    'Q.jsx(Xy,{children:e("subscribe.renew_order_event.description")})' =>
        'Q.jsx(Xy,{children:2===Number(t.value)?"最后一期流量达到下方比例时，可选择付款后立即生效。普通续费只延长有效期，未适配的客户端默认普通续费。":e("subscribe.renew_order_event.description")})',
    'Q.jsx($y,{control:r.control,name:"change_order_event_id"' =>
        'Q.jsx(OperationsCycleSettings,{form:r}),Q.jsx($y,{control:r.control,name:"change_order_event_id"',
    'Q.jsx($y,{control:o.control,name:"ticket_must_wait_reply"' =>
        'Q.jsx(OperationsLimit,{form:o,name:"ticket_daily_limit",label:"每人 24 小时新建工单上限",help:"关闭后重新创建仍计数，0 表示不限。",integer:true}),Q.jsx(OperationsLimit,{form:o,name:"ticket_auto_close_days",label:"普通工单自动关闭天数",help:"0 表示关闭此功能。填 3 时，普通工单自最后更新满 72 小时自动关闭，无需客服先回复。每次更新重新计时，历史消息保留。提现工单和来源不明的旧工单由人工关闭。",integer:true}),Q.jsx($y,{control:o.control,name:"ticket_must_wait_reply"',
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
$cycles = require __DIR__ . '/prepare-cycle-theme.php';
writeAsset("$dir/operations.json", json_encode(['source' => $file, 'file' => $output, 'cycles' => $cycles], JSON_THROW_ON_ERROR));
echo "后台组件已生成 $output\n";
