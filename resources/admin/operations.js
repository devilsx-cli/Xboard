// The pinned admin distribution provides React (H), its JSX runtime (Q),
// the existing form controls and its authenticated admin API client.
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

function OperationsLimit({form, name, label, help, integer = false}) {
    const current = form.watch(name);
    const [draft, setDraft] = H.useState("");
    H.useEffect(() => setDraft(current == null ? "" : String(current)), [current]);
    return Q.jsxs("div", {className: "space-y-2", children: [
        Q.jsx("label", {htmlFor: name, className: "text-base font-medium", children: label}),
        Q.jsx(u8e, {id: name, type: "number", min: 0, max: integer ? 1000 : 21474836.47,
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
