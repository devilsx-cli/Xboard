<?php
// The bundled default theme ships as a compiled Vue application. Keep the
// upstream file untouched, including its original order API and authentication.
$theme = file_get_contents("$root/theme/Xboard/assets/umi.js");
$helpers = file_get_contents("$root/resources/js/subscription-cycles.js");
if ($theme === false || $helpers === false) {
    throw new RuntimeException('无法读取默认主题或套餐周期组件');
}
$integrations = [
    'function LN(e,t,n){return EN.post("/user/order/save",{plan_id:e,period:t,coupon_code:n})}' =>
        '$original',
    'L=()=>v(this,null,(function*(){yield Promise.all([M(),i.getUserSubscribe(),F(),I()])}))' =>
        'cycleOffer=Et(false),cycleBusy=Et(false),cycleRefresh=async()=>{await i.getUserSubscribe();cycleOffer.value=await canAdvanceCycle(w.value)},L=()=>Promise.all([M(),cycleRefresh(),F(),I()])',
    '(null==(g=b.value)?void 0:g.expired_at)&&((null==(y=b.value)?void 0:y.expired_at)||0)<Date.now()/1e3?' =>
        'cycleOffer.value?(_r(),Rr(_,{key:40,type:"primary",class:"mt-5 mr-2",loading:cycleBusy.value,onClick:()=>advanceCycle(cycleBusy,cycleRefresh)},{default:hn(()=>[Dr("提前进入下一周期")]),_:1},8,["loading"])):$r("",true),(null==(g=b.value)?void 0:g.expired_at)&&((null==(y=b.value)?void 0:y.expired_at)||0)<Date.now()/1e3?',
    'yield LN(i.value,b.value,null==(e=h.value)?void 0:e.code)' =>
        'yield cycleOrder(i.value,b.value,null==(e=h.value)?void 0:e.code,n.plan_id)',
];
foreach ($integrations as $needle => $replacement) {
    if (substr_count($theme, $needle) !== 1) {
        throw new RuntimeException('默认主题版本变化，请复核套餐周期接入位置 ' . substr($needle, 0, 60));
    }
    $theme = str_replace($needle, $replacement === '$original' ? $needle . "\n" . $helpers . "\n" : $replacement, $theme);
}
$asset = 'assets/xboard-cycles-' . substr(hash('sha256', $theme), 0, 16) . '.js';
if (!is_file("$dir/$asset")) {
    writeAsset("$dir/$asset", $theme);
}
return $asset;
