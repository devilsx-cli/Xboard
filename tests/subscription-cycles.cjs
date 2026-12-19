// Run after scripts/prepare-admin.php. No request can leave the test browser.
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const {chromium} = require("playwright");
const root = path.resolve(process.argv[2] || path.join(__dirname, "../public/assets/admin"));
const {cycles, file: admin} = JSON.parse(fs.readFileSync(path.join(root, "operations.json")));
const html = `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<script>window.routerBase="/";window.settings={title:"Local QA",theme:{color:"default"},version:"qa",i18n:["zh-CN"],
assets_path:"/theme/Xboard/assets",cycleOptions:{advance:true,choice:true,percent:100}}</script>
<div id="app"></div><script type="module" src="/${cycles}"></script>`;
const plan = {id: 1, name: "月付", transfer_enable: 100, month_price: 1500, quarter_price: null, half_year_price: null,
    year_price: null, two_year_price: null, three_year_price: null, onetime_price: null, reset_price: 500, content: ""};
async function check(browser, width) {
    const page = await browser.newPage({viewport: {width, height: 740}, locale: "zh-CN", serviceWorkers: "block"});
    const errors = [], writes = [];
    let prepaid = false;
    page.setDefaultTimeout(5000);
    page.on("pageerror", error => errors.push(error.message));
    if (process.env.DEBUG_CYCLE) {
        page.on("console", msg => console.log(msg.text().slice(0, 230)));
        page.on("request", request => console.log(request.url().slice(0, 128)));
    }
    await page.addInitScript(() => {
        localStorage.setItem("VUE_NAIVE_ACCESS_TOKEN", JSON.stringify({value: "fixture", time: Date.now(), expire: null}));
    });
    const user = {uuid: "qa-buyer", email: "test@example.test", u: 0, d: 107374182400, transfer_enable: 107374182400,
        plan_id: 1, plan, expired_at: 1966040000, next_reset_at: 1960940000, subscribe_url: "https://example.test"};
    await page.route("**/*", async route => {
        const {pathname, searchParams} = new URL(route.request().url());
        if (pathname === "/") return route.fulfill({contentType: "text/html", body: html});
        if (pathname === "/" + cycles) return route.fulfill({path: path.join(root, cycles)});
        let data = [];
        if (pathname.endsWith("/info") || pathname.endsWith("/getSubscribe")) data = user;
        if (pathname.endsWith("/getStat")) data = [0, 0, 0];
        if (pathname.endsWith("/config")) data = {currency_symbol: "¥", app_name: "Local QA"};
        if (pathname.endsWith("/plan/fetch")) data = plan;
        if (pathname.endsWith("/advance-cycle/preview")) data = prepaid && searchParams.has("period") ? {
            eligible: false, reason: "future_reset", old_next_reset_at: 1960940000, can_advance: true
        } : {
            eligible: true, action: searchParams.has("period") ? "restart" : "advance",
            old_expired_at: 1966040000, normal_expired_at: 1966040000,
            new_expired_at: 1963760000, new_next_reset_at: 1961060000, quota: 107374182400,
            remaining: 0, confirmation: "confirmed"
        };
        if (pathname.endsWith("/advance-cycle") || pathname.endsWith("/order/save")) {
            writes.push({pathname, body: route.request().postDataJSON()});
            if (pathname.endsWith("/advance-cycle")) user.d = 0;
            data = true;
        }
        return route.fulfill({json: {status: "success", data}});
    });
    const click = text => page.getByRole("button", {name: text, exact: true}).click();
    const dialog = page.locator("dialog[open]");
    try {
        await page.goto("https://cycle.test/#/dashboard");
        await click("提前进入下一周期");
        assert.ok(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth));
        await click("取消");
        assert.equal(writes.length, 0);
        await click("提前进入下一周期");
        await click("确认提前进入");
        await page.getByRole("button", {name: /提前进入下一周期/}).waitFor({state: "hidden"});
        assert.equal(writes[0].body.confirmation, "confirmed");
        prepaid = true;
        await page.goto("https://cycle.test/#/plan/1");
        await click("下单");
        await page.getByText(/无需再次付款/).waitFor();
        await click("返回");
        assert.equal(writes.length, 1);
        prepaid = false;
        for (const mode of ["正常续费", "付款后立即生效"]) {
            user.d = user.transfer_enable;
            await page.goto("https://cycle.test/#/plan/1");
            await page.reload();
            await click("下单");
            await click("取消");
            await click("下单");
            const saved = page.waitForResponse(response => response.url().includes("/order/save"));
            await click(mode);
            await saved;
            const request = writes.at(-1);
            assert.ok(request.pathname.endsWith("/order/save"));
            assert.equal(request.body.period, "month_price");
            assert.equal(request.body.renewal_mode, mode === "正常续费" ? undefined : "restart");
            assert.equal(request.body.cycle_confirmation, mode === "正常续费" ? undefined : "confirmed");
        }
        assert.equal(writes.length, 3);
        assert.deepEqual(errors, []);
        console.log("Cycle checkout OK", width);
    } catch (error) {
        console.error(errors, page.url(), (await page.locator("body").innerText()).slice(0, 420));
        throw error;
    } finally {
        await page.close();
    }
}
async function settings(browser) {
    const page = await browser.newPage({locale: "zh-CN", serviceWorkers: "block"});
    page.setDefaultTimeout(6000);
    const html = `<!doctype html><meta charset="utf-8">
        <script>window.settings={base_url:"/",secure_path:"qa",title:"Local QA",version:"qa",logo:""}</script>
        <script type="module" src="/${admin}"></script><div id="root"></div>`;
    const saves = [];
    if (process.env.DEBUG_CYCLE) {
        page.on("pageerror", error => console.log(error.message));
        page.on("console", msg => console.log(msg.text().slice(0, 210)));
        page.on("request", request => console.log(request.url().slice(0, 128)));
    }
    await page.addInitScript(() => {
        localStorage.setItem("XBOARD_ACCESS_TOKEN", JSON.stringify({value: "fixture", time: Date.now(), expire: null}));
        localStorage.setItem("i18nextLng", "zh-CN");
    });
    await page.route("**/*", async route => {
        const {pathname} = new URL(route.request().url());
        if (pathname === "/qa") return route.fulfill({contentType: "text/html", body: html});
        if (pathname === "/" + admin) return route.fulfill({path: path.join(root, admin)});
        if (pathname.endsWith("/config/save")) saves.push(route.request().postDataJSON());
        const data = pathname.endsWith("/config/fetch") ? {subscribe: {
            advance_cycle_enable: false, advance_cycle_percent: 100, renew_order_event_id: 2
        }} : [];
        return route.fulfill({json: {data, status: "success", code: 0}});
    });
    await page.goto("https://cycle.test/qa#/config/system/subscribe");
    await page.getByText("用户自主选择", {exact: true}).first().waitFor().catch(async error => {
        console.error(page.url(), (await page.locator("body").innerText()).slice(-780));
        throw error;
    });
    await page.getByLabel("允许提前进入下一周期").check();
    await page.locator("#advance_cycle_percent").fill("96");
    const submitted = page.waitForResponse(response => response.url().includes("/config/save"));
    await page.locator("#advance_cycle_percent").blur();
    await submitted;
    assert.equal(saves.at(-1).advance_cycle_percent, 96);
    assert.equal(saves.at(-1).advance_cycle_enable, true);
    assert.equal(Number(saves.at(-1).renew_order_event_id), 2);
    console.log("Cycle settings OK");
    await page.close();
}

(async () => {
    const browser = await chromium.launch({headless: true, executablePath: process.env.CHROMIUM_PATH});
    try {
        await settings(browser);
        for (const width of [375, 1280]) await check(browser, width);
    } finally {
        await browser.close();
    }
})().catch(error => {console.error(error); process.exitCode = 1;});
