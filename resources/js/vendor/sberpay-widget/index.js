import { g } from "./_commonjsHelpers-10dfc225.js";
const c = {
  localhostHttps: "https://localhost:3000",
  localhost: "http://localhost:3000",
  IFT: "https://ift.platiecom.ru",
  UAT: "https://psi.platiecom.ru",
  SANDBOX: "https://sandbox.platiecom.ru",
  PRODUCTION: "https://platiecom.ru"
}, b = {
  IFT: "https://10.134.146.247",
  PRODUCTION: "https://emoplati.ru",
  SANDBOX: "https://emoplati.ru"
}, w = (t) => c[t] || c.PRODUCTION, P = "/api/runtime-config", T = (t) => `${t}?t=${Date.now()}`, x = "iframe", y = (t) => b[t] ?? "", A = async (t) => {
  try {
    const e = await window.fetch(t, { method: "GET" });
    return e.ok ? e.json() : null;
  } catch {
    return null;
  }
}, E = async (t) => {
  const e = y(t), o = e ? await A(T(`${e}${P}`)) : null;
  return {
    launchMode: (o == null ? void 0 : o.launchMode) ?? x,
    getEndpoint: (r) => (o == null ? void 0 : o.endpoints[r]) || w(r)
  };
}, I = () => ({
  host: window.location.host,
  href: window.location.href
});
var a = { exports: {} };
a.exports = s;
a.exports.isMobile = s;
a.exports.default = s;
const C = /(android|bb\d+|meego).+mobile|armv7l|avantgo|bada\/|blackberry|blazer|compal|elaine|fennec|hiptop|iemobile|ip(hone|od)|iris|kindle|lge |maemo|midp|mmp|mobile.+firefox|netfront|opera m(ob|in)i|palm( os)?|phone|p(ixi|re)\/|plucker|pocket|psp|series[46]0|samsungbrowser.*mobile|symbian|treo|up\.(browser|link)|vodafone|wap|windows (ce|phone)|xda|xiino/i, M = /CrOS/, N = /android|ipad|playbook|silk/i;
function s(t) {
  t || (t = {});
  let e = t.ua;
  if (!e && typeof navigator < "u" && (e = navigator.userAgent), e && e.headers && typeof e.headers["user-agent"] == "string" && (e = e.headers["user-agent"]), typeof e != "string")
    return !1;
  let o = C.test(e) && !M.test(e) || !!t.tablet && N.test(e);
  return !o && t.tablet && t.featureDetect && navigator && navigator.maxTouchPoints > 1 && e.indexOf("Macintosh") !== -1 && e.indexOf("Safari") !== -1 && (o = !0), o;
}
var O = a.exports;
const S = /* @__PURE__ */ g(O), v = (t, e, o, r) => {
  const n = new URL(e, t);
  return S() || (n.searchParams.append("platform", "desktop"), n.searchParams.append("mode", "standalone")), o && n.searchParams.append("orderId", o), r && n.searchParams.append("params", r), n.toString();
}, D = (t) => {
  const e = new TextEncoder().encode(t), o = String.fromCharCode(...e);
  return btoa(o);
}, k = "/", U = "/otp-binding", R = "/fast-payment", l = (t, e, o = k, r) => {
  const n = { ...t, orderId: t.bankInvoiceId };
  return new Promise(async (F, p) => {
    try {
      const i = r ?? (await E(e)).getEndpoint(e), { href: d, host: h } = I(), m = {
        ...n,
        href: d,
        host: h,
        version: "0.8.2"
      }, u = n.personalizedSessionId ? R : o, f = D(JSON.stringify(m));
      window.location.assign(
        v(i, u, n.orderId, f)
      );
    } catch {
      p("return");
    }
  });
}, B = (t) => ({
  open: (e) => l(e, t),
  openBoundCardPayment: (e) => l(e, t, U)
}), _ = (t) => B(t), $ = (...t) => _(...t);
export {
  $ as createWidget,
  _ as createWidgetInternal
};
