// Run after scripts/prepare-admin.php with Playwright available to Node.
// node tests/admin-navigation.cjs [admin asset directory] [webkit|chromium]
// All traffic, including admin API calls, is intercepted in the browser context.
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const {webkit, chromium, devices} = require("playwright");

const root = path.resolve(process.argv[2] || path.join(__dirname, "../public/assets/admin"));
const engine = process.argv[3] || "webkit";
const entry = JSON.parse(fs.readFileSync(path.join(root, "manifest.json")))["index.html"];
const overlay = JSON.parse(fs.readFileSync(path.join(root, "operations.json")));
assert.equal(overlay.source, entry.file);
const html = `<!doctype html><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<script>window.settings={base_url:"/",secure_path:"qa",title:"Local QA",version:"test",logo:""}</script>
<link rel="stylesheet" href="/${entry.css[0]}"><link rel="stylesheet" href="/ops.css">
<script src="/locales/zh-CN.js"></script><script type="module" src="/${overlay.file}"></script>
<div id="root"></div>`;
const plan = {id: 1, name: "Standard"};
const users = ["buyer@example.test", "inviter@example.test", "buyer+tag@example.test", "otherbuyer@example.test"]
    .map((email, index) => ({
        id: 21 + index, email, plan, plan_id: 1, created_at: 1793905200, updated_at: 1793905200,
        expired_at: 1831905200, transfer_enable: 90000000, u: 0, d: 0, online_count: 0, t: 0,
        banned: 0, is_admin: 0, is_staff: 0, balance: 0, commission_balance: 0
    }));
const [buyer, inviter, tagged] = users;
buyer.invite_user = inviter;
const orders = [buyer, tagged].map((user, index) => ({
    id: 110 + index, trade_no: "QA100" + index, user_id: user.id, user, invite_user: inviter,
    created_at: 1793905200, updated_at: 1793905200, paid_at: 1793905299, period: "month_price",
    status: 3, type: 1, plan_id: 1, total_amount: 999, commission_status: 1, commission_balance: 99, plan
}));

async function check(browser, name, device) {
    const page = await browser.newPage({...device, locale: "zh-CN", serviceWorkers: "block"});
    page.setDefaultTimeout(6500);
    const requests = [], errors = [];
    page.on("pageerror", error => errors.push(error.message));
    await page.addInitScript(() => {
        localStorage.setItem("XBOARD_ACCESS_TOKEN", JSON.stringify({value: "mock", time: Date.now(), expire: null}));
        localStorage.setItem("i18nextLng", "zh-CN");
    });
    await page.route("**/*", async route => {
        const {hostname, pathname} = new URL(route.request().url());
        if (hostname !== "admin.test") return route.fulfill({status: 204});
        if (pathname === "/qa") return route.fulfill({contentType: "text/html", body: html});
        if (pathname === "/ops.css") return route.fulfill({path: path.join(__dirname, "../public/assets/admin-operations.css")});
        if ([entry.css[0], overlay.file, "locales/zh-CN.js"].includes(pathname.slice(1))) {
            return route.fulfill({path: path.join(root, pathname.slice(1))});
        }
        const body = route.request().postDataJSON() || {};
        let data = [];
        if (pathname.endsWith("/order/fetch")) {
            requests.push(["orders", body.filter]);
            data = orders;
        } else if (pathname.endsWith("/order/detail")) {
            data = orders.find(order => order.id === body.id);
        } else if (pathname.endsWith("/user/fetch")) {
            requests.push(["users", body.filter]);
            const email = body.filter.find(filter => filter.id === "email")?.value;
            data = users.filter(user => !email || (email.startsWith("eq:")
                ? user.email === email.slice(3) : user.email.includes(email)));
            // Keep a loading interval between the old drawer unmount and new rows.
            await new Promise(resolve => setTimeout(resolve, 180));
        } else if (pathname.endsWith("/plan/fetch")) data = [plan];
        await route.fulfill({json: {data, total: data.length || 0, code: 0, status: "success"}});
    });
    const text = value => page.getByText(value, {exact: true}).first();
    const press = locator => device.hasTouch ? locator.tap() : locator.click();
    const unlocked = async () => {
        await page.locator("[role=dialog], [role=menu]").first().waitFor({state: "detached"});
        await page.waitForFunction(() => !document.body.hasAttribute("data-scroll-locked")
            && getComputedStyle(document.body).pointerEvents !== "none");
        assert.notEqual(await page.evaluate(() => document.body.style.position), "fixed", "stale drawer lock");
    };
    const account = async user => {
        await unlocked();
        await text(user.email).waitFor();
        assert.equal(await page.locator(".ops-user-tools input").first().inputValue(), user.email);
        assert.equal(await text(users[3].email).count(), 0);
    };
    const link = user => page.getByRole("dialog").getByRole("link", {name: user.email, exact: true});
    await page.goto("https://admin.test/qa#/finance/order");
    await press(text(orders[0].trade_no));
    await press(link(buyer));
    await account(buyer);
    assert.deepEqual(requests.filter(([type]) => type === "users"), [
        ["users", [{id: "email", value: "eq:" + buyer.email}]]
    ]);
    await press(text(buyer.email));
    if (device.hasTouch) {
        const scroll = page.locator(".ops-drawer-scroll");
        await link(inviter).scrollIntoViewIfNeeded();
        assert.ok(await scroll.evaluate(node => node.scrollTop > 0), "long user details must scroll");
    }
    await press(link(inviter));
    await account(inviter);
    await press(text(inviter.email));
    await page.getByRole("dialog").waitFor();
    await page.goBack();
    await account(buyer);
    await page.goBack();
    await press(text(orders[1].trade_no));
    await press(link(tagged));
    await account(tagged);
    await press(text(tagged.email));
    await page.getByRole("dialog").waitFor();
    if (device.hasTouch) {
        const overlay = page.locator("[data-vaul-overlay]");
        await overlay.evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
        await overlay.tap({position: {x: 10, y: 10}});
    } else {
        await page.getByRole("dialog").evaluate(el => Promise.all(el.getAnimations().map(animation => animation.finished)));
        // Radix keeps a fading tooltip on its Escape stack until it unmounts.
        await page.locator("[role=tooltip]").first().waitFor({state: "detached"});
        await page.keyboard.press("Escape");
    }
    await unlocked();
    await press(text("重置"));
    await text(buyer.email).waitFor();
    await page.goto("https://admin.test/qa#/finance/order?user_id=eq:21&status=0");
    await text(orders[0].trade_no).waitFor();
    assert.deepEqual(requests.filter(([type]) => type === "orders").at(-1),
        ["orders", [{id: "user_id", value: "eq:21"}, {id: "status", value: 0}]]);
    await unlocked();
    if (device.hasTouch) {
        await press(text(orders[0].trade_no));
        await link(inviter).waitFor();
        await page.setViewportSize({width: 900, height: 420});
        await unlocked();
        await page.setViewportSize(device.viewport);
        await press(text(orders[0].trade_no));
        await press(link(inviter));
        await account(inviter);
    }
    assert.deepEqual(errors, []);
    console.log("PASS", engine, name);
    await page.close();
}

(async () => {
    const browser = await ({webkit, chromium})[engine].launch({
        executablePath: process.env.ADMIN_TEST_BROWSER || undefined
    });
    try {
        const phone = devices["iPhone 13"];
        await check(browser, "iPhone / CriOS", {...phone, userAgent: phone.userAgent.replace(/Version\/[\d.]+/, "CriOS/130.0.0.0")});
        await check(browser, "small touchscreen", engine === "webkit" ? devices["iPhone SE"] : devices["Pixel 5"]);
        await check(browser, "desktop", {viewport: {width: 1440, height: 960}});
    } finally {
        await browser.close();
    }
})().catch(error => {console.error(error); process.exitCode = 1;});
