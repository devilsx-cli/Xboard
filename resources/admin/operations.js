// The pinned admin distribution provides React (H), its JSX runtime (Q),
// the existing form controls and its authenticated admin API client.

// Vaul normally releases the iOS body lock in onOpenChange. Following a
// link, going back or switching layouts can unmount an open drawer instead.
// Share the lock across overlapping drawers and release each owner once.
const operationsDrawerOwners = new Set();
function useOperationsDrawerLock(active, modal, lock, restore) {
    const owner = H.useRef(null);
    const release = H.useCallback(() => {
        if (operationsDrawerOwners.delete(owner) && !operationsDrawerOwners.size) restore();
    }, [restore]);
    H.useEffect(() => {
        if (!active || !Cet() || window.matchMedia("(display-mode: standalone)").matches) return;
        operationsDrawerOwners.add(owner);
        lock();
        const timer = modal ? undefined : window.setTimeout(release, 500);
        return () => {
            window.clearTimeout(timer);
            release();
        };
    }, [active, modal, lock, release]);
    return {restorePositionSetting: release};
}

function operationsUserLink(email) {
    return "/user/manage?" + new URLSearchParams({email}).toString();
}

function operationsOrderFilters(params) {
    const fields = ["user_id", "order_id", "commission_status", "status", "commission_balance"];
    return fields.flatMap(id => {
        const value = params.get(id);
        if (!value) return [];
        const numeric = id === "commission_status" || id === "status";
        return [{id, value: numeric ? parseInt(value, 10) : value}];
    });
}

function operationsUserFilters(conditions, fields) {
    return conditions.flatMap(({field, operator, value}) => {
        const definition = fields.find(item => item.value === field);
        if (!definition || !operator || value == null || value === "") return [];
        const condition = (op, operand) => ({id: field, value: op + ":" + operand});
        if (definition.type === "date") {
            if (!(value instanceof Date) || Number.isNaN(value.getTime())) return [];
            const start = new Date(value);
            start.setHours(0, 0, 0, 0);
            const next = new Date(start);
            next.setDate(start.getDate() + 1);
            const from = Math.floor(start.getTime() / 1000);
            const to = Math.floor(next.getTime() / 1000);
            if (operator === "eq") return [condition("gte", from), condition("lt", to)];
            return [operator === "gt" ? condition("gte", to) : condition(operator, from)];
        }
        return [condition(operator, definition.type === "boolean" ? Number(value) : value)];
    });
}

function OperationsTicketSearch({email, onSearch}) {
    const [value, setValue] = H.useState(email);
    return Q.jsxs("form", {
        className: "ops-search", role: "search",
        onSubmit: event => { event.preventDefault(); onSearch(value.trim()); },
        children: [
            Q.jsx(u8e, {type: "search", inputMode: "email", autoComplete: "off", "aria-label": "工单用户邮箱",
                placeholder: "输入完整邮箱查看历史工单", value, maxLength: 255,
                onChange: event => setValue(event.target.value)}),
            Q.jsx(Lf, {type: "submit", children: "查询"}),
            (value || email) && Q.jsx(Lf, {type: "button", variant: "outline", children: "清除",
                onClick: () => {setValue(""); onSearch("");}})
        ]
    });
}

function OperationsCycleSettings({form}) {
    const enabled = form.watch("advance_cycle_enable");
    const choice = Number(form.watch("renew_order_event_id")) === 2;
    return Q.jsxs("div", {className: "space-y-3", children: [
        Q.jsxs("label", {className: "flex items-center gap-2 text-base font-medium", children: [
            Q.jsx("input", {type: "checkbox", checked: !!enabled, className: "size-4",
                onChange: event => form.setValue("advance_cycle_enable", event.target.checked, {shouldDirty: true})}),
            "允许提前进入下一周期"
        ]}),
        Q.jsx("p", {className: "text-sm text-muted-foreground", children:
            "适用于按到期日每月重置的套餐。用户确认后立即使用已购的下一期，无需付款，剩余有效期相应缩短。"}),
        (enabled || choice) && Q.jsx(OperationsLimit, {form, name: "advance_cycle_percent", label: "已用流量比例（%）",
            help: "50 至 100，默认 100。提前进入和自主续费立即生效共用此条件。", integer: true, min: 50, max: 100})
    ]});
}

function OperationsLimit({form, name, label, help, integer = false, min = 0, max}) {
    const current = form.watch(name);
    const [draft, setDraft] = H.useState("");
    H.useEffect(() => setDraft(current == null ? "" : String(current)), [current]);
    return Q.jsxs("div", {className: "space-y-2", children: [
        Q.jsx("label", {htmlFor: name, className: "text-base font-medium", children: label}),
        Q.jsx(u8e, {id: name, type: "number", min, max: max ?? (integer ? 1000 : 21474836.47),
            step: integer ? 1 : 0.01, inputMode: integer ? "numeric" : "decimal", value: draft,
            onChange: event => setDraft(event.target.value),
            onBlur: event => {
                if (!draft.trim() || !event.target.reportValidity()) {
                    setDraft(String(current ?? "")); return;
                }
                if (Number(draft) !== Number(current)) form.setValue(name, integer ? Number(draft) : draft, {shouldDirty: true});
            }}),
        Q.jsx("p", {className: "text-sm text-muted-foreground", children: help})
    ]});
}

function OperationsReceipts() {
    const [open, setOpen] = H.useState(false);
    const [state, setState] = H.useState("review");
    const [page, setPage] = H.useState(1);
    const [selected, setSelected] = H.useState(null);
    const [note, setNote] = H.useState("");
    const [saving, setSaving] = H.useState(false);
    const list = pC({queryKey: ["paymentReceipts", state, page], enabled: open || state === "review",
        queryFn: () => IL(OL() + "/order/receipts", {params: {state, page}})});
    const rows = list.data?.data ?? [];
    async function resolve(event) {
        event.preventDefault();
        if (!selected || !note.trim() || saving) return;
        setSaving(true);
        try {
            await RL(OL() + "/order/resolveReceipt", {id: selected, resolution: note.trim()});
            setSelected(null); setNote("");
            if (rows.length === 1 && page > 1) setPage(page - 1);
            else await list.refetch();
        } catch (error) { gE.error(error?.message || "保存处理记录失败"); }
        finally { setSaving(false); }
    }
    return Q.jsxs("details", {className: "ops-receipts", onToggle: event => setOpen(event.currentTarget.open), children: [
        Q.jsx("summary", {children: state === "review" && list.data?.total ? "异常到账对账 · " + list.data.total + " 笔待核对" : "异常到账对账"}),
        open && Q.jsxs("section", {"aria-label": "异常到账", children: [
            Q.jsxs("div", {className: "ops-buttons", children: ["review", "resolved"].map(key =>
                Q.jsx(Lf, {type: "button", variant: key === state ? "default" : "outline",
                    "aria-pressed": key === state, onClick: () => {setSelected(null); setState(key); setPage(1);},
                    children: key === "review" ? "待核对" : "已处理"}, key))}),
            list.isError ? Q.jsx(Lf, {onClick: () => list.refetch(), children: "读取失败，重试"}) :
                list.isLoading ? Q.jsx("p", {children: "正在读取…"}) :
                !rows.length && Q.jsx("p", {children: "暂无记录"}),
            ...rows.map(row => Q.jsxs("article", {children: [
                Q.jsx("strong", {children: "订单 " + row.trade_no}),
                Q.jsx("p", {children: "渠道 #" + row.payment_id + " · 流水 " + row.callback_no}),
                Q.jsx("p", {children: "实收 " + (row.amount == null ? "金额未提供" : (Number(row.amount) / 100).toFixed(2)) + " · " + row.reason}),
                state === "resolved" ? Q.jsx("p", {children: "处理结果 · " + row.resolution + "（管理员 #" + row.resolved_by + "）"}) :
                selected !== row.id ? Q.jsx(Lf, {variant: "outline", onClick: () => {setSelected(row.id); setNote("");}, children: "登记处理结果"}) :
                Q.jsxs("form", {onSubmit: resolve, className: "ops-search", children: [
                    Q.jsx(u8e, {required: true, maxLength: 255, value: note, "aria-label": "处理结果",
                        placeholder: "填写已完成的人工处理，例如退款流水号", onChange: event => setNote(event.target.value)}),
                    Q.jsx(Lf, {type: "submit", disabled: saving || !note.trim(), children: "保存记录"})
                ]})
            ]}, row.id)),
            !!list.data && list.data.last_page > 1 && Q.jsxs("div", {className: "ops-buttons", children: [
                Q.jsx(Lf, {disabled: page <= 1, onClick: () => setPage(page - 1), children: "上一页"}),
                Q.jsx("span", {children: page + " / " + list.data.last_page}),
                Q.jsx(Lf, {disabled: page >= list.data.last_page, onClick: () => setPage(page + 1), children: "下一页"})
            ]})
        ]})
    ]});
}

function OperationsDynamicMonitor() {
    const [open, setOpen] = H.useState(false);
    return Q.jsxs(g3t, {open, onOpenChange: setOpen, children: [
        Q.jsx(p3t, {asChild: true, children: Q.jsxs(Lf, {
            type: "button", variant: "outline", size: "sm", className: "ops-limit-trigger h-8",
            title: "查看动态限速用户", "aria-label": "查看动态限速用户", children: [
                Q.jsx("svg", {"aria-hidden": true, width: 16, height: 16, viewBox: "0 0 24 24",
                    fill: "none", stroke: "currentColor", strokeWidth: 1.8, strokeLinecap: "round",
                    children: Q.jsx("path", {d: "M4 19a10 10 0 1 1 16 0ZM12 14l4-6M11 15h2"})}),
                Q.jsx("span", {children: "动态限速"})
            ]
        })}),
        Q.jsxs(v3t, {className: "ops-limit-sheet", onOpenAutoFocus: e => {
            // Keep the mobile keyboard closed until the user chooses to search.
            e.preventDefault();
            e.currentTarget.focus();
        }, children: [
            Q.jsxs(b3t, {className: "ops-limit-title", children: [
                Q.jsx(x3t, {children: "动态限速"}),
                Q.jsx(w3t, {children: "按用户汇总 · 打开期间每 10 秒刷新"})
            ]}),
            open && Q.jsx(OperationsLimitList, {})
        ]})
    ]});
}

function OperationsLimitList() {
    const [draft, setDraft] = H.useState("");
    const [search, setSearch] = H.useState("");
    const [node, setNode] = H.useState("");
    const [page, setPage] = H.useState(1);
    const scroll = H.useRef(null);
    const list = pC({
        queryKey: ["dynamicLimits", node, search, page], refetchInterval: 10000, retry: false,
        staleTime: 0, gcTime: 0, refetchOnMount: "always",
        queryFn: ({signal}) => IL(OL() + "/user/dynamicLimits", {signal, params: {
            page, node_id: node || undefined, search: search || undefined
        }})
    });
    const data = list.data;
    H.useEffect(() => {
        if (!data) return;
        if (node && !data.nodes.some(n => String(n.id) === node)) {
            setNode(""); setPage(1);
        } else if (page !== data.page) setPage(data.page);
    }, [data, node, page]);
    H.useEffect(() => { if (scroll.current) scroll.current.scrollTop = 0; }, [node, search, page]);
    const clock = seconds => new Date(seconds * 1000).toLocaleTimeString("zh-CN", {hour12: false});
    const release = seconds => {
        const delta = seconds - data.server_time;
        const remaining = delta < 60 ? "不足 1 分钟" : "约 " + Math.ceil(delta / 60) + " 分钟";
        const date = new Date(seconds * 1000);
        return (delta >= 86400 ? date.toLocaleDateString() + " " : "") + clock(seconds) + "（" + remaining + "）";
    };
    const missing = data?.nodes.filter(n => data.missing.includes(n.id)) || [];
    function limitRow(hit) {
        return Q.jsxs("div", {className: "ops-limit-hit", children: [
            Q.jsxs("div", {className: "ops-limit-line", children: [
                Q.jsx("span", {children: hit.node_name + " · #" + hit.node_id}),
                Q.jsx("strong", {children: hit.speed_mbps + " Mbps"})
            ]}),
            Q.jsx("small", {children: "触发均速 " + hit.trigger_mbps + " Mbps · 上报 " + clock(hit.reported_at)}),
            Q.jsx("small", {children: "预计解除 " + release(hit.expires_at)})
        ]}, hit.node_id);
    }
    return Q.jsxs(Q.Fragment, {children: [
        Q.jsxs("form", {className: "ops-limit-filters", role: "search", onSubmit: e => {
            e.preventDefault(); setSearch(draft.trim()); setPage(1);
        }, children: [
            Q.jsx(u8e, {type: "search", placeholder: "邮箱关键词或用户 ID", "aria-label": "邮箱关键词或用户 ID",
                value: draft, maxLength: 255, onChange: e => {
                    setDraft(e.target.value);
                    if (!e.target.value) { setSearch(""); setPage(1); }
                }}),
            Q.jsx(Lf, {type: "submit", children: "查询"}),
            Q.jsxs("select", {"aria-label": "按节点筛选", value: node, onChange: e => {
                setNode(e.target.value); setPage(1);
            }, children: [
                Q.jsx("option", {value: "", children: "全部已启用动态限速的节点"}),
                node && !data && Q.jsx("option", {value: node, children: "节点 #" + node}),
                data?.nodes.map(n => Q.jsx("option", {value: n.id, children: n.name + " · #" + n.id}, n.id))
            ]})
        ]}),
        Q.jsxs("div", {ref: scroll, className: "ops-limit-scroll", children: [
            list.isError ? Q.jsxs("div", {className: "ops-limit-empty", role: "alert", children: [
                "暂时无法获取限速状态。", Q.jsx(Lf, {variant: "outline", onClick: () => list.refetch(), children: "重试"})
            ]}) : !data ? Q.jsx("p", {className: "ops-limit-empty", children: "正在读取节点上报…"}) :
            Q.jsxs(Q.Fragment, {children: [
                missing.length > 0 && Q.jsxs("details", {className: "ops-limit-note", children: [
                    Q.jsx("summary", {children: missing.length + " 个节点暂无有效上报，未计入统计"}),
                    Q.jsx("p", {children: "请检查节点版本、运行状态和上报间隔。"}),
                    missing.map(n => Q.jsx("p", {children: n.name + " · #" + n.id}, n.id))
                ]}),
                data.users.length === 0 && Q.jsx("p", {className: "ops-limit-empty", children:
                    !data.nodes.length ? "尚未启用节点动态限速" : missing.length ? "暂无可显示的命中记录" :
                    search ? "没有匹配的限速用户" : "当前没有用户触发动态限速"}),
                data.users.map(user => Q.jsxs("article", {children: [
                    Q.jsxs("div", {className: "ops-limit-line", children: [
                        Q.jsx("b", {children: user.email}), Q.jsx("small", {children: "ID " + user.id})
                    ]}),
                    limitRow(user.limits[0]),
                    user.limits.length > 1 && Q.jsxs("details", {children: [
                        Q.jsx("summary", {children: "其他 " + (user.limits.length - 1) + " 个节点"}),
                        user.limits.slice(1).map(limitRow)
                    ]})
                ]}, user.id))
            ]})
        ]}),
        data && !list.isError && Q.jsxs("div", {className: "ops-limit-footer", children: [
            Q.jsxs("div", {children: [
                Q.jsx("b", {children: !data.nodes.length || missing.length === (node ? 1 : data.nodes.length)
                    ? "暂无统计" : (search ? "匹配 " : "已确认 ") + data.total + " 人"}),
                Q.jsx("small", {children: clock(data.server_time) + " 更新"})
            ]}),
            Q.jsx(Lf, {variant: "outline", size: "sm", disabled: data.page <= 1,
                onClick: () => setPage(data.page - 1), children: "上一页"}),
            Q.jsx("span", {children: data.page + " / " + data.last_page}),
            Q.jsx(Lf, {variant: "outline", size: "sm", disabled: data.page >= data.last_page,
                onClick: () => setPage(data.page + 1), children: "下一页"})
        ]})
    ]});
}

function OperationsDynamicLimit({form}) {
    const defaults = {enabled: false, trigger_time: 60, trigger_speed: 100, speed: 30,
        time: 600, duration: "", white_user_ids: []};
    const rule = {...defaults, ...form.watch("dynamic_limit")};
    const update = (key, value) => form.setValue("dynamic_limit", {...rule, [key]: value}, {shouldDirty: true});
    const numberField = (name, label, max) => Q.jsxs("label", {className: "space-y-1 text-sm", children: [
        label, Q.jsx(u8e, {type: "number", min: 1, max, step: 1, value: rule[name],
            onChange: e => update(name, e.target.value === "" ? "" : Number(e.target.value))})
    ]}, name);
    return Q.jsxs("div", {className: "space-y-3 rounded-xl border p-4", children: [
        Q.jsxs("label", {className: "flex items-center justify-between text-sm font-medium", children: [
            "节点动态限速", Q.jsx(oZt, {checked: !!rule.enabled, onCheckedChange: value => update("enabled", value)})]}),
        rule.enabled && Q.jsxs("div", {className: "grid gap-3 sm:grid-cols-2", children: [
            numberField("trigger_time", "均速统计窗口（秒）", 86400),
            numberField("trigger_speed", "触发均速（Mbps，上下行合计）", 16000),
            numberField("speed", "触发后限速（Mbps）", 15999),
            numberField("time", "限速持续时间（秒）", 2678400),
            Q.jsxs("label", {className: "space-y-1 text-sm sm:col-span-2", children: [
                "生效时段（北京时间，留空为全天）", Q.jsx(u8e, {value: rule.duration || "",
                    placeholder: "20:00-24:00,00:00-02:00", onChange: e => update("duration", e.target.value)})]}),
            Q.jsxs("label", {className: "space-y-1 text-sm sm:col-span-2", children: [
                "豁免用户 ID（英文逗号分隔）", Q.jsx(u8e, {value: (rule.white_user_ids || []).join(","),
                    placeholder: "101,205", onChange: e => update("white_user_ids", e.target.value === "" ? [] :
                        e.target.value.split(",").map(id => /^\d+$/.test(id.trim()) ? Number(id.trim()) : id.trim()))})]})
        ]})
    ]});
}
