// Included in the default theme alongside the existing authenticated API client.
async function cyclePreview(params = {}) {
    const response = await EN.get("/user/traffic/advance-cycle/preview", {params});
    return response.data;
}

async function canAdvanceCycle(percent) {
    const options = window.settings.cycleOptions;
    if (!options?.advance || percent < options.percent) return false;
    try {
        return !!(await cyclePreview())?.eligible;
    } catch {
        return false;
    }
}

function chooseCycle(offer) {
    const advance = offer.action === "advance";
    const date = timestamp => new Date(timestamp * 1000).toLocaleString("zh-CN", {
        year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", hour12: false
    });
    const size = bytes => (bytes / 1073741824).toLocaleString("zh-CN", {maximumFractionDigits: 2}) + " GB";
    const dialog = document.createElement("dialog");
    dialog.setAttribute("aria-labelledby", "cycle-title");
    dialog.setAttribute("aria-describedby", "cycle-terms");
    dialog.style.cssText = "margin:auto;border:0;border-radius:16px;width:min(92vw,420px);max-height:85dvh;overflow:auto;padding:22px;box-sizing:border-box;color:CanvasText;background:Canvas;box-shadow:0 16px 80px #0004;font:15px/1.6 system-ui";
    const add = (tag, text, parent = dialog) => {
        const node = document.createElement(tag);
        node.textContent = text;
        parent.appendChild(node);
        return node;
    };
    const title = add("h2", advance ? "提前进入下一周期" : "选择续费方式");
    title.id = "cycle-title";
    title.style.cssText = "font-size:19px;font-weight:600;margin:0 0 12px";
    add("p", advance ? "立即使用已购买的下一期，无需再次付款。" :
        "正常续费保留剩余时间，流量按原计划恢复。选择立即生效，付款后从新周期开始计时。");
    function row(label, value) {
        const line = add("div", "");
        line.style.cssText = "display:flex;flex-wrap:wrap;justify-content:space-between;gap:4px 12px;margin:9px 0";
        add("span", label, line);
        add("strong", value, line);
    }
    row("当前到期", date(offer.old_expired_at));
    if (!advance) row("正常续费后到期", date(offer.normal_expired_at));
    row(advance ? "提前后到期" : "立即生效预计到期", date(offer.new_expired_at));
    if (offer.new_next_reset_at < offer.new_expired_at) row("生效后下次重置", date(offer.new_next_reset_at));
    row("新周期流量", size(offer.quota));
    const lost = Math.ceil((offer.normal_expired_at - offer.new_expired_at) / 3600);
    const time = lost >= 24 ? "约 " + (lost / 24).toFixed(1) + " 天" : "约 " + lost + " 小时";
    const terms = add("p", (advance ? "提前进入" : "立即生效") + "将放弃本期剩余时间" +
        (offer.remaining > 0 ? "和剩余流量" : "") + "，有效期减少" + time + "。生效后不可撤销。");
    terms.id = "cycle-terms";
    terms.style.cssText = "margin:16px 0;padding:10px 12px;border-radius:8px;background:#e6a23c24";
    const actions = add("div", "");
    actions.style.cssText = "display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end";
    function button(text, result, primary) {
        const action = add("button", text, actions);
        action.type = "button";
        action.style.cssText = "cursor:pointer;min-height:44px;padding:8px 14px;border:0;border-radius:8px;" +
            (primary ? "background:#16604b;color:white" : "background:#80808020;color:inherit");
        action.onclick = () => dialog.close(result);
    }
    button("取消", "cancel", false);
    if (!advance) button("正常续费", "extend", true);
    button(advance ? "确认提前进入" : "付款后立即生效", offer.action, advance);
    return new Promise(resolve => {
        dialog.onclose = () => {
            dialog.remove();
            resolve(dialog.returnValue || "cancel");
        };
        document.body.appendChild(dialog);
        dialog.showModal();
    });
}

async function advanceCycle(busy, refresh) {
    if (busy.value) return;
    busy.value = true;
    try {
        const offer = await cyclePreview();
        if (!offer?.eligible) {
            window.$message.warning("当前无法提前进入，请刷新订阅并检查未完成订单");
            return;
        }
        if (await chooseCycle(offer) !== "advance") return;
        const result = await EN.post("/user/traffic/advance-cycle", {confirmation: offer.confirmation});
        if (result.data) {
            window.$message.success("已提前进入下一周期");
            await refresh();
        }
    } finally {
        busy.value = false;
    }
}

async function cycleOrder(plan, period, coupon, currentPlan) {
    if (!window.settings.cycleOptions?.choice || Number(plan) !== Number(currentPlan) ||
        ["reset_price", "onetime_price"].includes(period)) return LN(plan, period, coupon);
    const offer = await cyclePreview({plan_id: plan, period});
    if (!offer) return {};
    if (offer.reason === "future_reset") {
        const next = new Date(offer.old_next_reset_at * 1000).toLocaleDateString("zh-CN");
        const proceed = await window.$dialog.confirm({
            title: "已购买下一周期",
            content: "流量将在 " + next + " 重置，继续续费只延长有效期。" +
                (offer.can_advance ? "如需立即恢复，可在仪表盘提前进入下一周期，无需再次付款。" : ""),
            positiveText: "继续正常续费", negativeText: "返回", showIcon: false
        });
        if (!proceed) return {};
    }
    if (!offer.eligible) return LN(plan, period, coupon);
    const mode = await chooseCycle(offer);
    if (mode === "extend") return LN(plan, period, coupon);
    if (mode !== "restart") return {};
    return EN.post("/user/order/save", {
        plan_id: plan, period, coupon_code: coupon,
        renewal_mode: "restart", cycle_confirmation: offer.confirmation
    });
}
