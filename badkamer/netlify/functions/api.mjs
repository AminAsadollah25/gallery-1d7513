// Kleine server tussen het verkoopformulier en Airtable.
// De Airtable-sleutel staat alleen hier (Netlify environment variable), nooit in de browser.
// Alleen de acties hieronder zijn toegestaan; andere tabellen (zoals Sync instellingen) zijn niet bereikbaar.
// Iedereen logt in met een persoonlijke code uit "Badkamer verkopers". Verkopers zien alleen hun eigen orders;
// beheerders zien alles en beheren de verkopers. ACCESS_CODE (Netlify) is de noodcode voor beheer.

import crypto from "node:crypto";

const BASE = process.env.AIRTABLE_BASE || "apprg09P0WXuq0rzl";
const T = {
  rel: "tblxZx3pO1pt37SZG", // Relaties
  art: "tblflzdxZAO4aCgVu", // Artikelen
  pak: "tblHEO5vWtnSA4kVr", // Badkamer pakketten
  upg: "tblElNRfyMPz3KzmX", // Badkamer upgrades
  ord: "tbl0vRCH72NdNOW2M", // Badkamer orders
  reg: "tblaFJnyCVwAJx4UT", // Badkamer orderregels
  lev: "tblWnJXRB591VAfD1", // Badkamer leveranciers
  ond: "tblCICnqPvxnwgIMp", // Badkamer onderdelen
  vk: "tblnRzUX5noE9m9tI",  // Badkamer verkopers
};
const VK = { pin: "fldARAfnb2znxUPll", pinNodig: "fld0FbGqHdULl25J1", totp: "fldmsWgatOTYF6qbZ", totpActief: "fldzP3GcWbJ5fSVkW", naam: "fld6VmxLgstYALSw8", code: "fldLhe0vT5aprB2wa", rol: "fldQ7HNWhZAdXdYvb", actief: "fldDUXrwsAlKyAtyQ", email: "fldTQS1d1uJhh7f9q", tel: "fldl1SX4CC5Dr1wO0", login: "fldxTp7YHGFNuvtaX", codeDatum: "fld1G8plSczHUdaPS", opslag: "fldan2J4zfwdbTHwW" };
// Prijsopslag van de verkoper (bijv. 10 = alle prijzen die hij ziet 10% hoger, voor zijn commissie), vastgelegd op de order
const ORD_OPSLAG = "fldsobgilMgmYtf4k";
const opslagVan = v => { const n = Math.round(Number(v) || 0); return n > 0 && n <= 50 ? n : 0; };
// Goedkeuring bij een marge onder MIN_MARGE
const GK = { status: "fldPh2hoNWj25e4CZ", marge: "fldZw5cPoH0mAxyoR", door: "fldd1qrripmYD4ipI", op: "fldXG6abccDsMUKD2", reactie: "fldYfSwgxFjcZtXUt", reden: "fld54kzLI9JV676mZ", versie: "fldQjO0P3e7TyOtSb" };
const MARGE_VELD = "fldNzctp3jsuKfwdJ", KORTING_VELD = "fldE4mhMCb9lhqYY2", MIN_MARGE = 0.35;
const O = { verkoper: "fld6xoOuZha6Yexij", verkoperId: "fldPd1GRu4Kd2vjQS", status: "fldhkfLpjUt04onwS", exactId: "fld39NWuhp7DKmrus" };
// Velden voor het beheer-dashboard (geen handtekening of formulierdata: die zijn groot)
// Alle beslissingen over goedkeuring; alleen de server schrijft dit veld
const GK_HIST = "fldBwh2x4hmbtlEWl";
// Tijdelijke waarneming: een beheerder geeft een order aan een andere verkoper; de eigen verkoper blijft eigenaar
const WN = { id: "fldDlDwkBMINCymJp", naam: "fldmDLWPPtot8KfKI", tot: "fldTU4D0JWh6Ha5Px" };
const vandaag = () => new Intl.DateTimeFormat("sv-SE", { timeZone: "Europe/Amsterdam" }).format(new Date());
const waarneemt = (u, f) => !!u.id && f?.[WN.id] === u.id && (!f[WN.tot] || f[WN.tot] >= vandaag());
// Een goedkeuring geldt alleen voor die prijs en inhoud; het formulier zet ze als 'inhoud' in de order-JSON
const JSON_VELD = "fldeYw0PvEml1JcJt";
function gkVersie(f) { try { return String(JSON.parse(f?.[JSON_VELD]).inhoud || ""); } catch { return ""; } }
function histRegel(oud, wat, marge, opm) {
  const d = new Intl.DateTimeFormat("nl-NL", { timeZone: "Europe/Amsterdam", day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" }).format(new Date()).replace(",", "");
  const regel = [d, wat, typeof marge === "number" ? "marge " + (marge * 100).toFixed(1).replace(".", ",") + "%" : "", String(opm || "").replace(/\s+/g, " ").trim()].filter(Boolean).join(" | ");
  return [oud, regel].filter(Boolean).join("\n").slice(-5000);
}
// Annuleren door het beheer: de order blijft bestaan, maar niemand kan hem meer bewerken of versturen
const ANN = { info: "fldaDZos27BFm5zAY", vorige: "fldyQJr2Vt5Skk0SF" };
const nietGeannuleerd = r => { if (r.fields?.fldhkfLpjUt04onwS === "Geannuleerd") throw new Fail(409, "bad_request", "Deze order is geannuleerd."); };
const ORD_ADMIN = [ANN.info, "fldJwcYL3itv3lt8I", "fld4YG1SQMDZ0z1zq", "fldfkGmRYq5fq8zBm", WN.id, WN.naam, WN.tot, GK_HIST, GK.status, GK.marge, GK.door, GK.op, GK.reactie, GK.reden, "fldr72EvSG7cQGvJi", "fldZml0moCee9wDm4", "fldrI2vyYjR0uCEJw", "fldhkfLpjUt04onwS", "fldYdNEpk7qan0wif", "fldAI9KgGanil4f17", "fld6xoOuZha6Yexij", "fldPd1GRu4Kd2vjQS", "fldNzctp3jsuKfwdJ", "fldljWPPlsWoqx5Ks", "fldKWzFZQJnjofO6z", "fldXZMwv3gWFbZUmv", "fld5HHPPO2QaKZMUn", "flda28DE4BREpa9wj", "fldJGMRSo3a1AXQHm", "fld3DgCfcj4TUOwyw", "fldZjfxnENfLIJpzG", "fldFIVEt6LnU38Rrm", "fldPv2MVjO8CGYNAx"];
const REL_FIELDS = ["fldcuASIPQCUQei30", "fldhPuYjCpknPiYF5", "fldT8we6MEL43xbWY", "fldC0989e2hSnyG0q", "fldBbEI9mqzDExPbZ", "fld0V1vNSde0OdAxr", "fldsWFkhGBxRSpofv"];
const ART_FIELDS = ["fldrHdHMKvcA6PX4I", "fldonc2CQ6CNu6UHI", "fldf6c1D4Ebqx4zdY", "fld66bhS7SRJYI39U", "fld2sKAFzfXXjvQZw", "fldn9o5SSIjqjCQod", "fldwGNsfp08cwG49X", "fldNnCssSRAIMsf2s",
  "fldNms45idhAUF0Io", "fld5fXIftmkG98ewX", "fldQjiD72IDUhxHO6", "fldhTaQuBGOBGlgb5", "fldO0wZTFrXeiw5ua"]; // + zoekcode, extra omschrijving, verkoop-opmerkingen, barcode
const PAK_FIELDS = ["fldnG4eQgqAsOJagG", "fldetoKVHYvjNznUh", "fldHlGFEo1nqxCtEe", "fldnXAJnpqT1O64uW", "fldKI0TAQwQv4v6tK", "fld9XRHFtLPfh1m3Z", "fldjykmKI8oa8Npq6", "fldKNIzZpisWllX38", "fldDQa6SKW3D2F50k", "fldS6b5ve0WtMXNEs", "fld8NnCzMGqktU1jF"];
const UPG_FIELDS = ["fldRaFahswCddshXf", "fldAAC4Ezm2nJ0l63", "fldcq0UCLYpTog1fr", "fldmupd1lBOG6Qsej", "fldFDFgr1hAjBCFuj", "fldUiwjN9eW7eJTTP", "fldbaFO0qFczWU9Vl", "fldFyCNPwExbJG5qy", "fldIsPzOIRrO5sBoC", "fld8VP4m7rrSVVx7B"];
// Velden die het formulier in Badkamer orders mag schrijven
const ORD_WRITE = new Set(["fld58xv4BZ5lPeouo", "fldB9O0Qxsr2gVHqX", "fldrgrJHxWSmosXbp", "fldiDBi7XYLCRW67e", "fldZzg4VXEmebQ5Ds", "fldhXK1WwQLKTOuYl", "fldrPAOHI5yTrlGhH", "fldZml0moCee9wDm4", "fldhkfLpjUt04onwS", "fld6xoOuZha6Yexij", "fldAI9KgGanil4f17", "fldzdF2SMp78jWJCC", "fldrI2vyYjR0uCEJw", "fldVaakhfS7FR5nIg", "fld4av3cWJCzsBFup", "fldZjfxnENfLIJpzG", "fldtjawfpDu2cE54a", "fldZYZ4FTwjynF6Lh", "fldvEDw2nDPaMpVWj", "fldycdxAzfuHVm9pu", "fldU9SPTvaZpm8JfL", "fldDszrRvki1F99dt", "fldUzk8Gz0wdOWuvW", "fldTYBXzLGSzeYTgk", "fldnash9dvP6cCBxv", "fldPv2MVjO8CGYNAx", "fldl0LEfTekP5Xomq", "fldrshouPbhAoWGvS", "fldKWzFZQJnjofO6z", "fldJ3VQsBPSW6ME8f", "fldX313TIfcL8H5KP", "fldE4mhMCb9lhqYY2", "fldYdNEpk7qan0wif", "fldEexHOijIkBVBK1", "fldSUEJeMM83KFVNc", "fldJwcYL3itv3lt8I", "fldzXsLlw4hq5IfQf", "fldPA13g3eKW09xA7", "fld37fz81UfoWYsb8", "fldLXVVNPpDnLghZO", "fldXZMwv3gWFbZUmv", "fldxWZWqgOxRXLNU5", "fldYLjfuFZ73YOo1n", "fldeYw0PvEml1JcJt", "fldNzctp3jsuKfwdJ", "fldljWPPlsWoqx5Ks", "fld54kzLI9JV676mZ"]);
const ORD_READ = [ANN.info, WN.id, WN.naam, WN.tot, GK.versie, GK.status, GK.marge, GK.door, GK.reactie, GK.reden, "fldr72EvSG7cQGvJi", "fldPd1GRu4Kd2vjQS", "fld5HHPPO2QaKZMUn", "flda28DE4BREpa9wj", "fldJGMRSo3a1AXQHm", "fld3DgCfcj4TUOwyw", "fldlDVzaCDy9mCtQH", "fldrI2vyYjR0uCEJw", "fldhkfLpjUt04onwS", "fldYdNEpk7qan0wif", "fldAI9KgGanil4f17", "fldXZMwv3gWFbZUmv", "fld6xoOuZha6Yexij", "fldeYw0PvEml1JcJt", "fldYLjfuFZ73YOo1n", "fld5t6II9cqH4Erpe", "fldZjfxnENfLIJpzG"];
const REG_WRITE = new Set(["fldIFUxv4vB0WHb63", "fldjtj1MRoqJDl32e", "fldfkqPrjBLHn8bve", "fldmLe18tpTrsBqjU", "fldZuTFQlv4OGlK4b", "fldociuEcgRvHyERC", "fldee4jj5m3NEdXB7", "fldU7D2ngw3UhFLrt", "fldVO5mxqJrAjGdyv", "fld52sdBnQBkbkbov", "fldDuNjSVTjYSPflP", "fldUsIrhfylzAbfwJ"]);

const json = (status, body) => new Response(JSON.stringify(body), { status, headers: { "content-type": "application/json", "cache-control": "no-store" } });
class Fail extends Error { constructor(status, code, message, extra) { super(message); this.status = status; this.code = code; this.extra = extra } }

async function at(method, path, { query, body } = {}) {
  const url = new URL(`https://api.airtable.com/v0/${BASE}/${path}`);
  for (const [k, v] of Object.entries(query || {})) {
    if (Array.isArray(v)) v.forEach(x => url.searchParams.append(k, x));
    else if (v != null) url.searchParams.set(k, String(v));
  }
  let res;
  try {
    res = await fetch(url, { method, headers: { Authorization: `Bearer ${process.env.AIRTABLE_TOKEN}`, "content-type": "application/json" }, body: body ? JSON.stringify(body) : undefined });
  } catch { throw new Fail(503, "server_unavailable", "Airtable is niet bereikbaar.") }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    const msg = data?.error?.message || data?.error?.type || data?.error || `HTTP ${res.status}`;
    if (res.status === 429 || res.status >= 500) throw new Fail(503, "server_unavailable", String(msg));
    throw new Fail(502, "tool_error", String(msg));
  }
  return data;
}
const out = r => ({ id: r.id, createdTime: r.createdTime, cellValuesByFieldId: r.fields || {} });
const list = async (table, query) => (await at("GET", table, { query: { returnFieldsByFieldId: true, ...query } })).records.map(out);

// Zoektekst veilig in een Airtable-formule zetten
const stempelVan = json => { try { return String(JSON.parse(json).S.stempel || ""); } catch { return ""; } };
const str = s => '"' + String(s).replace(/\\/g, "\\\\").replace(/"/g, '\\"') + '"';
// Telefoonnummer: alleen cijfers, zonder 0031/+31/0 vooraan, zodat 06…, +316… en 00316… elkaar vinden
function phoneDigits(s) {
  let d = String(s).replace(/\D/g, "");
  if (d.startsWith("0031")) d = d.slice(4);
  else if (d.startsWith("31") && d.length >= 11) d = d.slice(2);
  if (d.startsWith("0") && d.length >= 9) d = d.slice(1);
  return d;
}
function terms(q) {
  const s = String(q || "").toLowerCase().trim().slice(0, 100);
  if (/^[\d\s+()\-\/.]+$/.test(s) && s.replace(/\D/g, "").length >= 9) return [phoneDigits(s)];
  return s.split(/\s+/).filter(Boolean).slice(0, 5).map(t => {
    const d = t.replace(/\D/g, "");
    return /^[\d+()\-\/.]+$/.test(t) && d.length >= 3 ? d : t;
  });
}
const allIn = (hay, ts) => "AND(" + ts.map(t => `FIND(${str(t)},${hay})`).join(",") + ")";
const isRec = v => typeof v === "string" && /^rec[A-Za-z0-9]{14}$/.test(v);

// ---------- inloggen ----------
const normCode = c => String(c || "").toUpperCase().replace(/[^A-Z0-9]/g, "").slice(0, 32);
const CODE_CHARS = "ABCDEFGHJKMNPQRSTUVWXYZ23456789"; // zonder 0/O, 1/I/L
function newCode() {
  const b = crypto.getRandomValues(new Uint8Array(8));
  const s = [...b].map(x => CODE_CHARS[x % CODE_CHARS.length]).join("");
  return s.slice(0, 4) + "-" + s.slice(4);
}
const userCache = new Map(); // code -> { user, t }
const fails = new Map();     // ip -> { n, t }
const vkUser = r => ({ id: r.id, naam: r.fields?.[VK.naam] || "", rol: r.fields?.[VK.rol] || "Verkoper", pinNodig: !!r.fields?.[VK.pinNodig], opslag: opslagVan(r.fields?.[VK.opslag]) });
async function whoIs(rawCode) {
  const code = normCode(rawCode);
  if (!code) return null;
  if (code === normCode(process.env.ACCESS_CODE)) return { id: null, naam: "Beheer", rol: "Beheerder", nood: true, pinNodig: false, opslag: 0 };
  const c = userCache.get(code);
  if (c && Date.now() - c.t < 30000) return c.user;
  const recs = (await at("GET", T.vk, { query: {
    returnFieldsByFieldId: true, maxRecords: 1, "fields[]": [VK.naam, VK.rol, VK.pinNodig, VK.opslag],
    filterByFormula: `AND({Actief},REGEX_REPLACE(UPPER({Code}&""),"[^A-Z0-9]","")=${str(code)})`,
  } })).records;
  const user = recs.length && recs[0].fields?.[VK.naam] ? vkUser(recs[0]) : null;
  userCache.set(code, { user, t: Date.now() });
  return user;
}
const isAdmin = u => u?.rol === "Beheerder";
// Controleur (eindbezoek na het inmeten): ziet en wijzigt alle orders, maar maakt geen nieuwe
const isCtrl = u => u?.rol === "Controleur";
const alleOrders = u => isAdmin(u) || isCtrl(u);

// ---------- Google Authenticator (TOTP, RFC 6238) ----------
const B32 = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
function b32enc(buf) { let bits = 0, val = 0, out = ""; for (const b of buf) { val = ((val << 8) | b) & 0xffff; bits += 8; while (bits >= 5) { out += B32[(val >>> (bits - 5)) & 31]; bits -= 5; } } if (bits > 0) out += B32[(val << (5 - bits)) & 31]; return out; }
function b32dec(s) { let bits = 0, val = 0; const out = []; for (const ch of String(s).toUpperCase().replace(/[^A-Z2-7]/g, "")) { val = ((val << 5) | B32.indexOf(ch)) & 0xffff; bits += 5; if (bits >= 8) { out.push((val >>> (bits - 8)) & 255); bits -= 8; } } return Buffer.from(out); }
function totpAt(secret, counter) {
  const msg = Buffer.alloc(8); msg.writeBigUInt64BE(BigInt(counter));
  const h = crypto.createHmac("sha1", b32dec(secret)).update(msg).digest();
  const o = h[h.length - 1] & 15;
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1000000).padStart(6, "0");
}
const usedTotp = new Map(); // geheim+teller -> tijd (een code werkt maar één keer)
function totpOk(secret, code) {
  code = String(code || "").replace(/\D/g, "");
  if (!secret || code.length !== 6) return false;
  const c = Math.floor(Date.now() / 30000);
  for (const d of [0, -1, 1]) {
    const key = secret + ":" + (c + d);
    if (totpAt(secret, c + d) === code && !usedTotp.has(key)) { usedTotp.set(key, Date.now()); return true; }
  }
  return false;
}
// Catalogus: pakketten, opties, leveranciers, onderdelen en de Exact-prijzen
async function catalogus() {
  const [pak, upg, lev, ond] = await Promise.all([
    list(T.pak, { pageSize: 50, "fields[]": PAK_FIELDS }),
    list(T.upg, { pageSize: 100, "fields[]": UPG_FIELDS }),
    list(T.lev, { pageSize: 20, "fields[]": ["fldPZgN0Qewbc5BQP", "fldnqmFcifUQNZti3", "fldxiPnZZIWgpgG8K", "flduzpHmvYZp6NYt0"] }).catch(() => []),
    list(T.ond, { pageSize: 100, "fields[]": ["fldtL67vGDL10ohdI", "fldKR9PpoYcRd75ec"] }).catch(() => []),
  ]);
  // Prijzen uit Exact (via de sync in Artikelen) voor pakketten en opties met een Exact artikelcode
  const codes = [...new Set([...pak.map(r => r.cellValuesByFieldId.fldetoKVHYvjNznUh), ...upg.map(r => r.cellValuesByFieldId.fldAAC4Ezm2nJ0l63)]
    .map(c => String(c || "").trim()).filter(Boolean))].slice(0, 80);
  const exact = {};
  if (codes.length) {
    const arts = await list(T.art, { filterByFormula: "OR(" + codes.map(c => `{Code}=${str(c)}`).join(",") + ")", "fields[]": ["fldrHdHMKvcA6PX4I", "fld2sKAFzfXXjvQZw", "fldn9o5SSIjqjCQod", "fldwGNsfp08cwG49X", "fld66bhS7SRJYI39U"] }).catch(() => []);
    for (const a of arts) {
      const v = a.cellValuesByFieldId;
      if (!v.fld66bhS7SRJYI39U) exact[v.fldrHdHMKvcA6PX4I] = { prijs: v.fld2sKAFzfXXjvQZw ?? null, kost: v.fldn9o5SSIjqjCQod ?? null, per: v.fldwGNsfp08cwG49X || "" };
    }
  }
  return { pak, upg, lev, ond, exact };
}

/* ================= Marge op de server =================
   De kostprijzen komen hier uit Airtable, niet uit de browser: een aangepaste browser kan de goedkeuring
   onder 35% zo niet omzeilen. Zelfde regels als totals() in index.html en kostprijsVan in api.php: samen wijzigen.
   Uitkomst: de kostprijs van de hele order, of null als die niet volledig bekend is. */
const TOT_VELD = "fldYdNEpk7qan0wif", EUR_VELD = "fldljWPPlsWoqx5Ks";
const MODEL = { "Badkamer renovatie": "badkamer", "Badkamer realisatie": "badkamer", "Toilet renovatie": "toilet", "Tegelvloer": "vloer", "Slabdeal": "materiaal", "Losse afname": "materiaal" };
const SAN = {
  meubel: ["badmeubel", "wastafel", "kraan", "clickwaste", "spiegel", "kolomkast"],
  douche: ["inloopdouche", "douchecabine", "doucheset", "douchegoot", "radiator"],
  sunshower: ["sunshower"], bad: ["bad", "badkraan"],
  toilet: ["onderblok", "toiletset", "fontein", "fonteinkraan", "fonteinsifon"],
  toiletRen: ["fontein", "fonteinkraan", "clickwaste", "fonteinsifon", "spiegel", "fonteinkast", "toiletset", "bidet"],
  tegels: ["vloertegel", "wandtegel", "accenttegel"],
};
const r2 = n => Math.round(n * 100) / 100, getal = v => Number(v) || 0, lijstje = v => Array.isArray(v) ? v : [];
const keuzeNaam = v => v && typeof v === "object" ? v.name : v;

export function kostprijsVan(S, cat, arts, opslag) {
  const factor = 1 + Math.max(0, Math.min(50, getal(opslag))) / 100, x = n => n > 0 ? r2(n * factor) : n;
  const exact = code => { const e = cat.exact?.[String(code || "").trim()]; return e && e.prijs > 0 ? { prijs: r2(e.prijs * 1.21), kost: e.kost > 0 ? r2(e.kost * 1.21) : null } : null; };
  const prijzen = (c, code, prijs, kost) => { const e = exact(c[code]); return { prijs: x(e ? e.prijs : getal(c[prijs])), kost: x(e?.kost ?? (getal(c[kost]) > 0 ? getal(c[kost]) : null)) }; };
  const velden = r => r.cellValuesByFieldId || {};
  const pakken = cat.pak.map(r => ({ id: r.id, c: velden(r) })).filter(r => r.c.fldS6b5ve0WtMXNEs).map(({ id, c }) => ({
    id, code: c.fld9XRHFtLPfh1m3Z || "", deal: keuzeNaam(c.fldnG4eQgqAsOJagG) || "Badkamer", extras: Number(c.fldDQa6SKW3D2F50k ?? -1),
    margeSch: typeof c.fldHlGFEo1nqxCtEe === "number" ? c.fldHlGFEo1nqxCtEe : null, ...prijzen(c, "fldetoKVHYvjNznUh", "fldKNIzZpisWllX38", "fld8NnCzMGqktU1jF"),
  })).sort((a, b) => a.code < b.code ? -1 : a.code > b.code ? 1 : 0);
  const upgrades = cat.upg.map(r => ({ id: r.id, c: velden(r) })).filter(r => r.c.fldIsPzOIRrO5sBoC).map(({ id, c }) => ({
    id, naam: c.fldmupd1lBOG6Qsej || "", deals: lijstje(c.fldRaFahswCddshXf).map(keuzeNaam).filter(Boolean), ...prijzen(c, "fldAAC4Ezm2nJ0l63", "fldUiwjN9eW7eJTTP", "fld8VP4m7rrSVVx7B"),
  }));
  const budget = {}, niveau = {};
  lijstje(cat.ond).forEach(r => { const c = velden(r); if (c.fldtL67vGDL10ohdI && getal(c.fldKR9PpoYcRd75ec) > 0) budget[c.fldtL67vGDL10ohdI] = x(getal(c.fldKR9PpoYcRd75ec)); });
  lijstje(cat.lev).forEach(r => { const c = velden(r); if (c.flduzpHmvYZp6NYt0) niveau[r.id] = getal(c.fldnqmFcifUQNZti3); });
  const artikel = id => { const c = arts[id]; if (!c) return null; const incl = n => n > 0 ? r2(n * 1.21 * factor) : null; return { prijs: incl(c.fld2sKAFzfXXjvQZw), kost: incl(c.fldn9o5SSIjqjCQod) }; };

  // Eén deel van de order (deal, pakket, opties, producten); null = kostprijs niet volledig bekend
  const deel = s => {
    const m = MODEL[s.deal];
    if (!m) return null;
    const actief = g => g === "tegels" ? true : g === "toiletRen" ? m === "toilet" : g === "sunshower" ? m === "badkamer" : (m === "toilet" || m === "vloer") ? false
      : m === "materiaal" ? true : g === "bad" ? !!s.bad : g === "toilet" ? !!(s.toilet || s.deal === "Toilet renovatie") : true;
    const extra = lijstje(s.tegelsExtra), ruimtes = lijstje(s.ruimtes).map(r => "tegels@" + r.id), rijen = [];
    for (const g of Object.keys(SAN)) if (actief(g)) for (const t of SAN[g]) { rijen.push([t, g]); extra.filter(e => (e.groep || "tegels") === g && e.type === t).forEach(e => rijen.push([e.key, g])); }
    for (const g of ruimtes) extra.filter(e => e.groep === g).forEach(e => rijen.push([e.key, g]));
    const gekozen = mode => rijen.map(([key, g]) => ({ key: String(key), g, s: s.san?.[key] })).filter(r => r.s?.mode === mode);
    const groepActief = g => SAN[g] ? actief(g) : ruimtes.includes(g);
    const eigen = lijstje(s.overig).filter(o => String(o.naam || "").trim() && (o.groep === "opties" ? m !== "materiaal" : groepActief(o.groep) && m !== "materiaal" && o.prijs > 0))
      .map(o => r2(Math.max(1, getal(o.aantal) || 1) * Math.max(0, getal(o.prijs))));
    const eigenSom = eigen.reduce((a, v) => a + (v > 0 ? v : 0), 0);

    if (m === "materiaal") {
      let kost = 0;
      for (const r of gekozen("weet")) {
        const a = artikel(r.s.prodId), n = getal(r.s.aantal) || 1;
        if (a?.prijs > 0) { if (!(a.kost > 0)) return null; kost += n * a.kost; }
        else if (r.s.prijs > 0) return null;
      }
      lijstje(s.overig).filter(o => o.groep !== "opties" && groepActief(o.groep) && o.prijs > 0).forEach(o => { kost += Math.max(1, getal(o.aantal) || 1) * o.prijs; });
      return kost > 0 ? r2(kost) : null;
    }
    const kies = u => (u.deals.length ? u.deals : ["Badkamer renovatie", "Badkamer realisatie"]).includes(s.deal);
    if (m === "vloer") {
      const v = s.vloer || {}, pak = pakken.find(p => p.id === v.pak && p.deal === "Tegelvloer");
      const m2 = getal(v.m2), m2tot = r2(m2 * (1 + (v.visgraat === "ja" ? .2 : v.visgraat === "nee" ? .1 : 0))), prijs = pak ? r2(m2tot * pak.prijs) : 0;
      const basis = !pak || !prijs ? null : pak.kost ? r2(m2tot * pak.kost) : pak.margeSch != null ? r2(prijs * (1 - pak.margeSch)) : null;
      if (!basis) return null;
      let kost = basis;
      const opNaam = n => upgrades.find(u => u.naam.toLowerCase() === n.toLowerCase());
      const regel = (u, q) => { kost += u.kost > 0 ? r2(u.kost * q) : r2(q * u.prijs); };
      const plint = v.plinten && v.plType ? opNaam("Plinten " + v.plType) : null;
      if (plint && v.plM > 0) regel(plint, r2(v.plM * 1.1));
      const warm = v.vv && v.ondergrond ? opNaam("Vloerverwarming " + v.ondergrond) : null;
      if (warm && v.m2 > 0) regel(warm, Math.max(1, Math.round(v.m2 / 10)));
      return r2(kost + eigenSom);
    }
    const n = (s.toilet ? 1 : 0) + (s.bad ? 1 : 0), abc = pakken.filter(p => p.deal === "Badkamer");
    const pak = m === "toilet" ? pakken.find(p => p.deal === "Toilet renovatie") : abc.find(p => p.extras === n) || abc.find(p => p.code === ["A", "B", "C"][n]);
    if (!(pak?.kost > 0)) return null;
    if (m === "toilet" && !(s.budget > 0)) return null;
    let kost = pak.kost + eigenSom;
    const weet = gekozen("weet");
    const zon = m === "badkamer" ? weet.filter(r => r.g === "sunshower").reduce((a, r) => a + (getal(r.s.aantal) || 1), 0) : 0;
    for (const u of upgrades.filter(kies)) {
      const q = zon && /montage sunshower/i.test(u.naam) ? zon : getal(s.upg?.[u.id]);
      if (q > 0 && u.prijs * q > 0) { if (!(u.kost > 0)) return null; kost += r2(u.kost * q); }
    }
    // Afroep: een upgrade die intussen uit de catalogus is, telt nog wel mee in de prijs maar heeft geen kostprijs meer
    const was = S.afroep && s.deelId ? lijstje(S.afroep.basis?.delen).find(d => d.id === s.deelId) : null;
    if (was && Object.entries(was.upg || {}).some(([id, u]) => s.upg?.[id] > 0 && u.prijs > 0 && !upgrades.some(y => y.id === id))) return null;
    if (m === "badkamer") for (const r of weet) {
      const a = artikel(r.s.prodId);
      if (!(a?.prijs > 0)) return null; // zonder prijs weten we niet of er een meerprijs is
      const bud = r.key.includes("_") || r.g === "sunshower" ? 0 : budget[r.key.split("_")[0]] || 0, meer = Math.max(0, r2((getal(r.s.aantal) || 1) * a.prijs - bud));
      if (meer > 0) { if (!(a.kost > 0)) return null; kost += r2(meer * a.kost / a.prijs); }
    }
    for (const r of gekozen("later")) {
      const est = budget[r.key.split("_")[0]], pct = niveau[r.s.lev];
      if (est && pct != null) kost += Math.round(est * pct);
    }
    return kost > 0 ? r2(kost) : null;
  };

  // Het deel dat open stond zit in de order zelf, de andere delen in secties
  const delen = [...lijstje(S.secties), { ...S, budget: S.klant?.budget }].map(deel);
  return delen.some(k => k == null) ? null : r2(delen.reduce((a, k) => a + k, 0));
}

// { m, kost, tot } van een order zoals hij wordt opgeslagen; null = niet te controleren (geen orderinhoud)
async function margeServer(f, opslag) {
  let S;
  try { S = JSON.parse(f?.[JSON_VELD]).S; } catch { return null; }
  if (!S || typeof S !== "object") return null;
  const cat = await catalogus(), ids = [...new Set([S, ...lijstje(S.secties)].flatMap(s => Object.values(s?.san || {}).map(k => k?.prodId)).filter(isRec))].slice(0, 200);
  const arts = {};
  for (let i = 0; i < ids.length; i += 50)
    (await list(T.art, { filterByFormula: "OR(" + ids.slice(i, i + 50).map(id => `RECORD_ID()=${str(id)}`).join(",") + ")", pageSize: 100, "fields[]": ["fld2sKAFzfXXjvQZw", "fldn9o5SSIjqjCQod"] }))
      .forEach(r => arts[r.id] = r.cellValuesByFieldId);
  let kost = null;
  try { kost = kostprijsVan(S, cat, arts, opslag); } catch (e) { console.error(e); }
  const tot = getal(f[TOT_VELD]);
  return { kost, tot, m: kost != null && tot > 0 ? (tot - kost) / tot : null };
}
const rond = m => Math.round(m * 1000) / 1000;

// Welke beheerder hoort bij deze code? (alle actieve beheerders met een actieve authenticator)
async function totpBeheerder(code) {
  const recs = await list(T.vk, { filterByFormula: `AND({Actief},{Rol}="Beheerder",{Authenticator actief})`, "fields[]": [VK.naam, VK.totp] });
  const r = recs.find(x => totpOk(x.cellValuesByFieldId[VK.totp], code));
  return r ? r.cellValuesByFieldId[VK.naam] : null;
}
const newPin = () => String(crypto.randomInt(0, 10000)).padStart(4, "0");
const pinFails = new Map(); // verkoper -> { n, t }
function mustAdmin(u) { if (!isAdmin(u)) throw new Fail(403, "forbidden", "Alleen voor beheerders."); }
// Een verkoper mag alleen zijn eigen orders zien en wijzigen
function mustOwn(u, fields) {
  if (alleOrders(u)) return;
  if (!fields || (fields[O.verkoperId] !== u.id && !waarneemt(u, fields))) throw new Fail(403, "forbidden", "Deze order is van een andere verkoper.");
}
// Geschiedenis bij wijzigingen van getekende orders: oude waarden en oude PDF's bewaren, niets gaat verloren
const HIST = { wijzigingen: "fld4YG1SQMDZ0z1zq", oudeVersies: "fldfkGmRYq5fq8zBm" };
const HIST_VELDEN = [
  ["fldYdNEpk7qan0wif", "totaal", "eur"], ["fldE4mhMCb9lhqYY2", "korting", "eur"], ["fldZml0moCee9wDm4", "omschrijving"],
  ["fldPv2MVjO8CGYNAx", "deal"], ["fldrI2vyYjR0uCEJw", "klantnaam"], ["fldVaakhfS7FR5nIg", "adres"], ["fld4av3cWJCzsBFup", "postcode"],
  ["fldZjfxnENfLIJpzG", "plaats"], ["fldtjawfpDu2cE54a", "telefoon"], ["fldvEDw2nDPaMpVWj", "e-mail"], ["fldJwcYL3itv3lt8I", "uitvoerperiode"],
];
const nlTijd = () => new Date().toLocaleString("nl-NL", { timeZone: "Europe/Amsterdam", day: "numeric", month: "numeric", year: "numeric", hour: "2-digit", minute: "2-digit" });
const toon = (v, t) => v == null || v === "" ? "leeg" : t === "eur" ? "€ " + Number(v).toLocaleString("nl-NL") : typeof v === "object" ? String(v.name ?? JSON.stringify(v)) : String(v);
function wijzigRegel(oud, nieuw, wie) {
  const d = [];
  for (const [id, label, t] of HIST_VELDEN) {
    if (!(id in nieuw)) continue;
    const a = toon(oud[id], t), b = toon(nieuw[id], t);
    if (a !== b) d.push(`${label}: ${a} → ${b}`);
  }
  return d.length ? `${nlTijd()} · ${wie}: ${d.join("; ")}` : "";
}

async function getOrder(u, id) {
  if (!isRec(id)) throw new Fail(400, "bad_request", "Ongeldige order.");
  const r = await at("GET", `${T.ord}/${id}`, { query: { returnFieldsByFieldId: true } });
  mustOwn(u, r.fields);
  return r;
}
async function listAll(table, query, max = 3000) {
  let all = [], offset;
  do {
    const res = await at("GET", table, { query: { returnFieldsByFieldId: true, pageSize: 100, ...query, ...(offset ? { offset } : {}) } });
    all = all.concat(res.records.map(out)); offset = res.offset;
  } while (offset && all.length < max);
  return all;
}
const sellerOut = r => ({ id: r.id, naam: r.cellValuesByFieldId[VK.naam] || "", code: r.cellValuesByFieldId[VK.code] || "", rol: r.cellValuesByFieldId[VK.rol] || "Verkoper",
  actief: !!r.cellValuesByFieldId[VK.actief], email: r.cellValuesByFieldId[VK.email] || "", tel: r.cellValuesByFieldId[VK.tel] || "",
  login: r.cellValuesByFieldId[VK.login] || null, codeDatum: r.cellValuesByFieldId[VK.codeDatum] || null,
  pin: r.cellValuesByFieldId[VK.pin] || "", pinNodig: !!r.cellValuesByFieldId[VK.pinNodig], totpActief: !!r.cellValuesByFieldId[VK.totpActief], opslag: opslagVan(r.cellValuesByFieldId[VK.opslag]) });

function pick(fields, allowed) {
  if (!fields || typeof fields !== "object") throw new Fail(400, "bad_request", "Geen velden.");
  const f = {};
  for (const [k, v] of Object.entries(fields)) {
    if (!allowed.has(k)) throw new Fail(400, "bad_request", `Veld ${k} mag niet worden geschreven.`);
    f[k] = v;
  }
  return f;
}

const actions = {
  ping: async (_, u) => {
    let totpActief; // alleen voor beheerders met een eigen code: is de authenticator al ingesteld?
    if (u.id) {
      const p = at("PATCH", `${T.vk}/${u.id}`, { body: { fields: { [VK.login]: new Date().toISOString() }, returnFieldsByFieldId: true } });
      if (u.rol === "Beheerder") { try { totpActief = !!(await p).fields?.[VK.totpActief]; } catch {} } else p.catch(() => {});
    }
    return { ok: true, me: { id: u.id, naam: u.naam, rol: u.rol, nood: !!u.nood, pinNodig: !!u.pinNodig, opslag: u.opslag || 0, totpActief } };
  },

  // Marge tonen: PIN controleren (5 fouten → 10 minuten wachten)
  pinCheck: async ({ pin }, u) => {
    if (!u.id || !u.pinNodig) return { ok: true };
    const f = pinFails.get(u.id);
    if (f && f.n >= 5 && Date.now() - f.t < 10 * 60000) throw new Fail(429, "too_many", "Te vaak een verkeerde PIN. Probeer het over 10 minuten opnieuw.");
    const r = await at("GET", `${T.vk}/${u.id}`, { query: { returnFieldsByFieldId: true } });
    if (String(pin || "") !== String(r.fields?.[VK.pin] || "") || !r.fields?.[VK.pin]) {
      pinFails.set(u.id, { n: (f && Date.now() - f.t < 10 * 60000 ? f.n : 0) + 1, t: Date.now() });
      throw new Fail(400, "bad_request", "Deze PIN klopt niet.");
    }
    pinFails.delete(u.id);
    return { ok: true };
  },

  pinWijzig: async ({ oud, nieuw }, u) => {
    if (!u.id) throw new Fail(400, "bad_request", "Log in met je eigen code.");
    if (!/^\d{4}$/.test(String(nieuw || ""))) throw new Fail(400, "bad_request", "De nieuwe PIN moet uit 4 cijfers bestaan.");
    const r = await at("GET", `${T.vk}/${u.id}`, { query: { returnFieldsByFieldId: true } });
    if (r.fields?.[VK.pin] && String(oud || "") !== String(r.fields[VK.pin])) throw new Fail(400, "bad_request", "Je huidige PIN klopt niet.");
    await at("PATCH", `${T.vk}/${u.id}`, { body: { fields: { [VK.pin]: String(nieuw) } } });
    return { ok: true };
  },

  catalog: () => catalogus(),

  searchKlant: async ({ q, limit }) => {
    const ts = terms(q);
    if (!ts.length || ts.join("").length < 2) return { records: [] };
    const hay = `LOWER({Naam}&" "&{Code}&" "&{E-mail}&" "&{Postcode}&" "&SUBSTITUTE({Postcode}&""," ","")&" "&REGEX_REPLACE({Telefoon}&"","[^0-9]",""))`;
    const records = await list(T.rel, { filterByFormula: `AND(NOT({Verwijderd in Exact}),${allIn(hay, ts)})`, maxRecords: Math.min(Number(limit) || 8, 10), "fields[]": REL_FIELDS });
    return { records };
  },

  searchArtikel: async ({ q, groep }) => {
    const ts = terms(q);
    if (!ts.length || ts.join("").length < 2) return { records: [] };
    // Zoeken in code, omschrijving, zoekcode, extra omschrijving en barcode; tot 100 resultaten
    const hay = `LOWER({Code}&" "&{Omschrijving}&" "&{Zoekcode}&" "&{Extra omschrijving}&" "&{Barcode})`;
    // Alleen de groep van het onderdeel (geen tegels onder Bad); zonder groep beide
    const inGroep = ["Sanitair", "Tegels"].includes(groep) ? `{Artikelgroep}="${groep}"` : `OR({Artikelgroep}="Sanitair",{Artikelgroep}="Tegels")`;
    const records = await list(T.art, { filterByFormula: `AND(NOT({Verwijderd in Exact}),${inGroep},${allIn(hay, ts)})`, maxRecords: 100, "fields[]": ART_FIELDS });
    return { records };
  },

  saveOrder: async ({ id, fields, totp, auto, basis, sleutel }, u) => {
    const f = pick(fields, ORD_WRITE);
    if (id != null && !isRec(id)) throw new Fail(400, "bad_request", "Ongeldige order.");
    // Een nieuwe order die dit apparaat al eerder stuurde (antwoord kwijt, pagina herladen): bijwerken, niet dubbel aanmaken
    if (!id && typeof sleutel === "string" && /^[a-z0-9]{10,40}$/.test(sleutel)) {
      // Mislukt het zoeken, dan toch opslaan: een order mag hierop nooit blijven hangen
      const al = await list(T.ord, { filterByFormula: `FIND(${str(sleutel)},{Formulierdata}&"")`, maxRecords: 1 }).catch(() => []);
      if (al[0]) id = al[0].id;
    }
    if (!id && isCtrl(u)) throw new Fail(403, "forbidden", "Een controleur kan geen nieuwe order maken. Open een bestaande order via Alle orders.");
    let bestaand = null;
    if (id) {
      // Bestaande order: alleen de eigen order, en de verkoper blijft wie hem gemaakt heeft
      bestaand = await getOrder(u, id);
      nietGeannuleerd(bestaand);
      delete f[O.verkoper];
    } else {
      // De verkoper komt van de inlogcode, nooit uit de browser
      f[O.verkoper] = u.naam;
      if (u.id) f[O.verkoperId] = u.id;
      f[ORD_OPSLAG] = u.opslag || 0;
    }
    if (f[O.status] && f[O.status] !== "Concept" && f[O.status] !== "Getekend") throw new Fail(400, "bad_request", "Ongeldige status.");
    if (auto) {
      // Automatisch bewaren raakt alleen concepten en overschrijft nooit werk van een ander apparaat
      if (f[O.status] !== "Concept") throw new Fail(400, "bad_request", "Alleen concepten worden automatisch bewaard.");
      if (bestaand) {
        if (bestaand.fields?.[O.status] !== "Concept") throw new Fail(409, "conflict", "Deze order is al getekend. Wijzigingen worden niet automatisch bewaard.");
        if (bestaand.fields?.[GK.status] === "Aangevraagd") throw new Fail(409, "bad_request", "Deze order wacht op goedkeuring.");
        const stempel = stempelVan(bestaand.fields?.[JSON_VELD]);
        if (stempel && !(Array.isArray(basis) && basis.includes(stempel))) throw new Fail(409, "conflict", "Deze order is op een ander apparaat gewijzigd.");
      }
    }
    // Marge onder 35%, of korting terwijl de marge nog onbekend is (kostprijs ontbreekt):
    // tekenen kan alleen met goedkeuring van een beheerder. De server rekent de marge zelf uit.
    if (f[O.status] === "Getekend") {
      const korting = Number(f[KORTING_VELD]) || 0, zei = typeof f[MARGE_VELD] === "number" ? f[MARGE_VELD] : null;
      const c = await margeServer(f, bestaand ? bestaand.fields?.[ORD_OPSLAG] : f[ORD_OPSLAG]);
      const m = c?.m ?? null, mOk = m != null;
      // Wat de browser zelf over de marge zegt, telt alleen nog als waarschuwing (onder 35%)
      const zeiLaag = zei != null && zei < MIN_MARGE;
      const nodig = !c || (mOk ? m < MIN_MARGE : korting > 0 || zeiLaag);
      const opgeslagen = mOk ? rond(m) : zeiLaag ? zei : null;
      if (opgeslagen != null) f[MARGE_VELD] = opgeslagen; else if (bestaand) f[MARGE_VELD] = null; else delete f[MARGE_VELD];
      if (mOk) f[EUR_VELD] = Math.round((c.tot - c.kost) / 1.21);
      else if (opgeslagen == null) { if (bestaand) f[EUR_VELD] = null; else delete f[EUR_VELD]; }
      if (nodig) {
        const g = bestaand?.fields || {};
        const versie = gkVersie(f);
        const marge = mOk ? m : zeiLaag ? zei : null;
        const alGoed = g[GK.status] === "Goedgekeurd" && !!versie && g[GK.versie] === versie && typeof g[GK.marge] === "number" && (marge == null || marge >= g[GK.marge] - 0.0005);
        if (!alGoed) {
          const door = totp ? await totpBeheerder(totp) : null;
          if (!door) throw new Fail(403, "goedkeuring", totp ? "De code van de manager klopt niet of is al gebruikt." : "Deze order heeft goedkeuring van het management nodig.", { marge: m });
          Object.assign(f, { [GK.status]: "Goedgekeurd", [GK.marge]: marge != null ? rond(marge) : 0, [GK.versie]: versie, [GK.door]: door + " (code)", [GK.op]: new Date().toISOString(), [GK_HIST]: histRegel(g[GK_HIST], "Goedgekeurd met code van " + door, marge, "") });
        }
      }
    }
    // Een bestaande klantkoppeling nooit leegmaken: automation 7 koppelt nieuwe klanten na het versturen,
    // en het formulier weet dat bij het bewerken niet altijd
    const REL = "fldzdF2SMp78jWJCC";
    if (bestaand && Array.isArray(f[REL]) && !f[REL].length && (bestaand.fields?.[REL] || []).length) delete f[REL];
    // Wijziging van een getekende order: oude waarden bewaren in 'Wijzigingen' (nieuwste bovenaan)
    if (bestaand && bestaand.fields?.[O.status] === "Getekend") {
      const regel = wijzigRegel(bestaand.fields, f, u.naam || "onbekend");
      if (regel) f[HIST.wijzigingen] = (regel + "\n" + (bestaand.fields[HIST.wijzigingen] || "")).trim().slice(0, 90000);
    }
    const r = id
      ? await at("PATCH", `${T.ord}/${id}`, { body: { fields: f, typecast: true, returnFieldsByFieldId: true } })
      : (await at("POST", T.ord, { body: { records: [{ fields: f }], typecast: true, returnFieldsByFieldId: true } })).records[0];
    // Ordernummer is een formule: opnieuw ophalen zodat het zeker mee komt
    const full = await at("GET", `${T.ord}/${r.id}`, { query: { returnFieldsByFieldId: true } });
    return { records: [out({ ...full, fields: Object.fromEntries(ORD_READ.map(k => [k, full.fields?.[k]]).filter(([, v]) => v != null)) })] };
  },

  createLines: async ({ records }, u) => {
    if (!Array.isArray(records) || !records.length || records.length > 10) throw new Fail(400, "bad_request", "1 tot 10 regels per keer.");
    const body = { records: records.map(r => ({ fields: pick(r?.fields, REG_WRITE) })), typecast: true };
    const orderIds = [...new Set(body.records.map(r => (r.fields.fldmLe18tpTrsBqjU || [])[0]))];
    if (orderIds.some(x => !isRec(x))) throw new Fail(400, "bad_request", "Elke regel hoort bij een order.");
    for (const oid of orderIds) await getOrder(u, oid);
    const res = await at("POST", T.reg, { body });
    return { ids: res.records.map(r => r.id) };
  },

  deleteLines: async ({ ids }, u) => {
    if (!Array.isArray(ids) || !ids.length || ids.length > 10 || !ids.every(isRec)) throw new Fail(400, "bad_request", "1 tot 10 regels per keer.");
    if (!alleOrders(u)) {
      const lines = await list(T.reg, { filterByFormula: "OR(" + ids.map(x => `RECORD_ID()=${str(x)}`).join(",") + ")", "fields[]": ["fldmLe18tpTrsBqjU"] });
      for (const oid of new Set(lines.map(l => (l.cellValuesByFieldId.fldmLe18tpTrsBqjU || [])[0]))) await getOrder(u, oid);
    }
    await at("DELETE", T.reg, { query: { "records[]": ids } });
    return { ok: true };
  },

  // Getekende order klaarzetten voor automation 7 (pas nadat de regels zijn opgeslagen)
  exactKlaar: async ({ id }, u) => {
    const r = await getOrder(u, id);
    nietGeannuleerd(r);
    if (r.fields?.fldhkfLpjUt04onwS !== "Getekend") throw new Fail(400, "bad_request", "Alleen getekende orders gaan naar Exact.");
    // Staat de order al in Exact, dan is dit een wijziging: automation 7 werkt de bestaande Exact-order bij
    if (r.fields?.fld5HHPPO2QaKZMUn === "Bezig") throw new Fail(409, "bad_request", "Exact is nog bezig met deze order. Probeer het zo opnieuw.");
    await at("PATCH", `${T.ord}/${id}`, { body: { fields: { fld5HHPPO2QaKZMUn: "Klaar voor Exact" }, typecast: true } });
    return { ok: true, wijziging: !!r.fields?.fld39NWuhp7DKmrus };
  },

  orderStatus: async ({ id }, u) => {
    const r = await getOrder(u, id);
    const f = r.fields || {};
    return { goedkeuring: { status: f[GK.status] || "", marge: f[GK.marge] ?? null, door: f[GK.door] || "", reactie: f[GK.reactie] || "", versie: f[GK.versie] || "" }, nr: f.fldy7Jq2dzAHhb6rO ?? null, relatie: (f.fldzdF2SMp78jWJCC || [])[0] || null, exact: f.fld5HHPPO2QaKZMUn || "", melding: f.flda28DE4BREpa9wj || "", klantmail: f.fld3DgCfcj4TUOwyw || "" };
  },

  // PDF met ordernummer bij de order zetten; daarna (optioneel) de klantmail klaarzetten
  uploadPdf: async ({ id, filename, data, mail, opnieuw }, u) => {
    if (typeof data !== "string" || !data || data.length > 6_500_000) throw new Fail(400, "bad_request", "PDF ontbreekt of is te groot.");
    const name = String(filename || "Koopovereenkomst.pdf").replace(/[^\w .,()\-]/g, "").slice(0, 120) || "Koopovereenkomst.pdf";
    const r = await getOrder(u, id);
    nietGeannuleerd(r);
    if (!r.fields?.fldy7Jq2dzAHhb6rO) throw new Fail(400, "bad_request", "De order heeft nog geen ordernummer uit Exact.");
    // De vorige koopovereenkomst gaat naar 'Oude versies' in plaats van te verdwijnen
    const vorige = r.fields?.fldJGMRSo3a1AXQHm || [];
    const leeg = { fldJGMRSo3a1AXQHm: [] };
    if (vorige.length) {
      const dag = new Date().toISOString().slice(0, 10);
      leeg[HIST.oudeVersies] = [...(r.fields?.[HIST.oudeVersies] || []).map(a => ({ id: a.id })),
        ...vorige.map(a => ({ url: a.url, filename: `Vervangen ${dag} - ${a.filename}` }))];
    }
    await at("PATCH", `${T.ord}/${id}`, { body: { fields: leeg } });
    let res;
    try {
      res = await fetch(`https://content.airtable.com/v0/${BASE}/${id}/fldJGMRSo3a1AXQHm/uploadAttachment`, {
        method: "POST",
        headers: { Authorization: `Bearer ${process.env.AIRTABLE_TOKEN}`, "content-type": "application/json" },
        body: JSON.stringify({ contentType: "application/pdf", file: data, filename: name }),
      });
    } catch { throw new Fail(503, "server_unavailable", "Airtable is niet bereikbaar.") }
    if (!res.ok) throw new Fail(502, "tool_error", "PDF uploaden mislukt: " + (await res.text()).slice(0, 200));
    // opnieuw = gewijzigde koopovereenkomst: ook als de klant de eerste al kreeg
    const zetMail = !!mail && !!r.fields?.fldvEDw2nDPaMpVWj && (!!opnieuw || r.fields?.fld3DgCfcj4TUOwyw !== "Verstuurd");
    if (zetMail) await at("PATCH", `${T.ord}/${id}`, { body: { fields: { fld3DgCfcj4TUOwyw: "Klaar" }, typecast: true } });
    return { ok: true, mail: zetMail };
  },

  // Verkoper vraagt goedkeuring aan voor een concept met een marge onder 35%
  goedkeuringVragen: async ({ id, reden }, u) => {
    const r = await getOrder(u, id);
    nietGeannuleerd(r);
    if (r.fields?.[O.status] !== "Concept") throw new Fail(400, "bad_request", "Alleen een concept kan goedkeuring krijgen.");
    reden = String(reden || "").trim().slice(0, 1000);
    if (!reden) throw new Fail(400, "bad_request", "Geef een korte reden.");
    const c = await margeServer(r.fields, r.fields?.[ORD_OPSLAG]);
    await at("PATCH", `${T.ord}/${id}`, { body: { typecast: true, fields: { ...(c?.m != null ? { [MARGE_VELD]: rond(c.m), [EUR_VELD]: Math.round((c.tot - c.kost) / 1.21) } : {}), [GK.status]: "Aangevraagd", [GK.reden]: reden, [GK.marge]: null, [GK.versie]: null, [GK.door]: null, [GK.op]: null, [GK.reactie]: null } } });
    return { ok: true };
  },

  // Verkoper vult de code van een manager in (ook als er al een aanvraag in het beheerpaneel wacht)
  goedkeuringCode: async ({ id, code, reden }, u) => {
    const key = "gk:" + (u.id || u.naam), f = pinFails.get(key);
    if (f && f.n >= 5 && Date.now() - f.t < 10 * 60000) throw new Fail(429, "too_many", "Te vaak een verkeerde code. Probeer het over 10 minuten opnieuw.");
    const r = await getOrder(u, id);
    nietGeannuleerd(r);
    if (r.fields?.[O.status] !== "Concept") throw new Fail(400, "bad_request", "Alleen een concept kan goedkeuring krijgen.");
    reden = String(reden || "").trim().slice(0, 1000);
    if (!reden) throw new Fail(400, "bad_request", "Geef een korte reden.");
    const door = await totpBeheerder(String(code || ""));
    if (!door) {
      pinFails.set(key, { n: (f && Date.now() - f.t < 10 * 60000 ? f.n : 0) + 1, t: Date.now() });
      throw new Fail(400, "bad_request", "Deze code klopt niet of is al gebruikt. Vraag de manager om de nieuwste code.");
    }
    pinFails.delete(key);
    const c = await margeServer(r.fields, r.fields?.[ORD_OPSLAG]), bekend = c?.m != null;
    const marge = bekend ? rond(c.m) : typeof r.fields?.[MARGE_VELD] === "number" ? r.fields[MARGE_VELD] : 0;
    await at("PATCH", `${T.ord}/${id}`, { body: { typecast: true, fields: { ...(bekend ? { [MARGE_VELD]: marge, [EUR_VELD]: Math.round((c.tot - c.kost) / 1.21) } : {}), [GK.status]: "Goedgekeurd", [GK.marge]: marge, [GK.versie]: gkVersie(r.fields), [GK.door]: door + " (code)", [GK.op]: new Date().toISOString(), [GK.reden]: reden, [GK.reactie]: null, [GK_HIST]: histRegel(r.fields?.[GK_HIST], "Goedgekeurd met code van " + door, r.fields?.[MARGE_VELD], reden) } } });
    return { ok: true, goedkeuring: { status: "Goedgekeurd", marge, door: "management", versie: gkVersie(r.fields) }, ...(bekend ? { servermarge: c.m } : {}) };
  },

  adminGoedkeuring: async ({ id, besluit, reactie }, u) => {
    mustAdmin(u);
    if (!["Goedgekeurd", "Afgewezen"].includes(besluit)) throw new Fail(400, "bad_request", "Ongeldig besluit.");
    const r = await getOrder(u, id);
    nietGeannuleerd(r);
    const fields = { [GK.status]: besluit, [GK.door]: u.naam, [GK.op]: new Date().toISOString(), [GK.reactie]: String(reactie || "").trim().slice(0, 300) || null };
    if (besluit === "Goedgekeurd") fields[GK.marge] = typeof r.fields?.[MARGE_VELD] === "number" ? r.fields[MARGE_VELD] : 0;
    fields[GK.versie] = besluit === "Goedgekeurd" ? gkVersie(r.fields) : null;
    fields[GK_HIST] = histRegel(r.fields?.[GK_HIST], besluit + " door " + u.naam, r.fields?.[MARGE_VELD], reactie);
    await at("PATCH", `${T.ord}/${id}`, { body: { typecast: true, fields } });
    return { ok: true };
  },

  // Google Authenticator instellen voor de ingelogde beheerder
  adminTotpStart: async (_, u) => {
    mustAdmin(u);
    if (!u.id) throw new Fail(400, "bad_request", "Log in met je eigen code om de authenticator in te stellen.");
    const secret = b32enc(crypto.randomBytes(20));
    await at("PATCH", `${T.vk}/${u.id}`, { body: { fields: { [VK.totp]: secret, [VK.totpActief]: false } } });
    const label = encodeURIComponent("De Badkamer Expert:" + u.naam);
    return { secret, uri: `otpauth://totp/${label}?secret=${secret}&issuer=${encodeURIComponent("De Badkamer Expert")}&digits=6&period=30` };
  },
  adminTotpConfirm: async ({ code }, u) => {
    mustAdmin(u);
    if (!u.id) throw new Fail(400, "bad_request", "Log in met je eigen code.");
    const r = await at("GET", `${T.vk}/${u.id}`, { query: { returnFieldsByFieldId: true } });
    if (!totpOk(r.fields?.[VK.totp], code)) throw new Fail(400, "bad_request", "Deze code klopt niet. Controleer de tijd op je telefoon en probeer de nieuwste code.");
    await at("PATCH", `${T.vk}/${u.id}`, { body: { fields: { [VK.totpActief]: true } } });
    return { ok: true };
  },

  adminResetPin: async ({ id }, u) => {
    mustAdmin(u);
    if (!isRec(id)) throw new Fail(400, "bad_request", "Ongeldige verkoper.");
    const rec = await at("PATCH", `${T.vk}/${id}`, { body: { fields: { [VK.pin]: newPin() }, returnFieldsByFieldId: true } });
    return { seller: sellerOut(out(rec)) };
  },

  // Mijn orders: een verkoper krijgt alleen zijn eigen orders; een beheerder kan "alle" vragen
  // Bijlage (foto of PDF) bij de order zetten, max. 10 per order
  uploadBijlage: async ({ id, filename, contentType, data }, u) => {
    const types = ["image/jpeg", "image/png", "image/webp", "application/pdf"];
    if (!types.includes(contentType)) throw new Fail(400, "bad_request", "Alleen foto's (jpg, png) en PDF.");
    if (typeof data !== "string" || !data || data.length > 5_600_000) throw new Fail(400, "bad_request", "Bestand ontbreekt of is groter dan 4 MB.");
    const r = await getOrder(u, id);
    if ((r.fields?.flduds0P4KwjE4i0s || []).length >= 10) throw new Fail(400, "bad_request", "Er staan al 10 bijlagen bij deze order.");
    const name = String(filename || "bijlage").replace(/[^\w .,()\-]/g, "").slice(0, 120) || "bijlage";
    let res;
    try {
      res = await fetch(`https://content.airtable.com/v0/${BASE}/${id}/flduds0P4KwjE4i0s/uploadAttachment`, {
        method: "POST",
        headers: { Authorization: `Bearer ${process.env.AIRTABLE_TOKEN}`, "content-type": "application/json" },
        body: JSON.stringify({ contentType, file: data, filename: name }),
      });
    } catch { throw new Fail(503, "server_unavailable", "Airtable is niet bereikbaar.") }
    if (!res.ok) throw new Fail(502, "tool_error", "Bijlage uploaden mislukt: " + (await res.text()).slice(0, 200));
    return { ok: true };
  },

  listOrders: async ({ all }, u) => {
    const alles = all && alleOrders(u);
    // Eigen orders, plus de orders die iemand tijdelijk waarneemt (verlopen waarnemingen vallen weg)
    const filter = alles ? null : u.id ? `OR({Verkoper ID}=${str(u.id)},{Waarnemer ID}=${str(u.id)})` : `{Verkoper ID}=""`;
    const gevonden = await list(T.ord, {
      pageSize: 60, maxRecords: 60, "fields[]": ORD_READ,
      "sort[0][field]": "Aangemaakt", "sort[0][direction]": "desc",
      ...(filter ? { filterByFormula: filter } : {}),
    });
    const records = alles || !u.id ? gevonden : gevonden.filter(r => r.cellValuesByFieldId[O.verkoperId] === u.id || waarneemt(u, r.cellValuesByFieldId));
    return { records };
  },

  // ---------- beheer ----------
  adminSellers: async (_, u) => {
    mustAdmin(u);
    const recs = await listAll(T.vk, { "sort[0][field]": "Naam" });
    return { sellers: recs.map(sellerOut) };
  },

  adminSaveSeller: async ({ id, naam, rol, actief, email, tel, pinNodig, opslag }, u) => {
    mustAdmin(u);
    naam = String(naam || "").trim().replace(/\s+/g, " ").slice(0, 60);
    if (!naam) throw new Fail(400, "bad_request", "Vul een naam in.");
    rol = ["Beheerder", "Controleur"].includes(rol) ? rol : "Verkoper";
    email = String(email || "").trim().slice(0, 120);
    if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) throw new Fail(400, "bad_request", "Ongeldig e-mailadres.");
    tel = String(tel || "").trim().slice(0, 40);
    if (id != null && !isRec(id)) throw new Fail(400, "bad_request", "Ongeldige verkoper.");
    if (id && id === u.id && (rol !== "Beheerder" || !actief)) throw new Fail(400, "bad_request", "Je kunt jezelf geen beheerder-af maken of uitschakelen.");
    const zelfdeNaam = await list(T.vk, { filterByFormula: `LOWER(TRIM({Naam}))=${str(naam.toLowerCase())}`, "fields[]": [VK.naam] });
    if (zelfdeNaam.some(r => r.id !== id)) throw new Fail(400, "bad_request", "Er is al een verkoper met deze naam.");
    const fields = { [VK.naam]: naam, [VK.rol]: rol, [VK.actief]: !!actief, [VK.email]: email || null, [VK.tel]: tel || null, [VK.pinNodig]: pinNodig == null ? rol !== "Beheerder" : !!pinNodig };
    if (opslag != null) fields[VK.opslag] = opslagVan(opslag);
    let rec, oudeNaam = null;
    if (id) {
      const old = await at("GET", `${T.vk}/${id}`, { query: { returnFieldsByFieldId: true } });
      oudeNaam = old.fields?.[VK.naam] || null;
      rec = await at("PATCH", `${T.vk}/${id}`, { body: { fields, typecast: true, returnFieldsByFieldId: true } });
    } else {
      fields[VK.code] = newCode(); fields[VK.codeDatum] = new Date().toISOString(); fields[VK.pin] = newPin();
      rec = (await at("POST", T.vk, { body: { records: [{ fields }], typecast: true, returnFieldsByFieldId: true } })).records[0];
    }
    userCache.clear();
    // Naam gewijzigd: ook op de bestaande orders van deze verkoper
    let bijgewerkt = 0;
    if (id && oudeNaam && oudeNaam !== naam) {
      const orders = await listAll(T.ord, { filterByFormula: `{Verkoper ID}=${str(id)}`, "fields[]": [O.verkoper] });
      for (let i = 0; i < orders.length; i += 10) {
        await at("PATCH", T.ord, { body: { records: orders.slice(i, i + 10).map(o => ({ id: o.id, fields: { [O.verkoper]: naam } })) } });
      }
      bijgewerkt = orders.length;
    }
    return { seller: sellerOut(out(rec)), ordersBijgewerkt: bijgewerkt };
  },

  adminResetCode: async ({ id }, u) => {
    mustAdmin(u);
    if (!isRec(id)) throw new Fail(400, "bad_request", "Ongeldige verkoper.");
    const rec = await at("PATCH", `${T.vk}/${id}`, { body: { fields: { [VK.code]: newCode(), [VK.codeDatum]: new Date().toISOString() }, returnFieldsByFieldId: true } });
    userCache.clear();
    return { seller: sellerOut(out(rec)) };
  },

  adminDeleteSeller: async ({ id }, u) => {
    mustAdmin(u);
    if (!isRec(id)) throw new Fail(400, "bad_request", "Ongeldige verkoper.");
    if (id === u.id) throw new Fail(400, "bad_request", "Je kunt jezelf niet verwijderen.");
    const orders = await list(T.ord, { filterByFormula: `{Verkoper ID}=${str(id)}`, maxRecords: 1, "fields[]": [O.verkoper] });
    if (orders.length) throw new Fail(400, "bad_request", "Deze verkoper heeft orders. Zet hem op niet actief in plaats van verwijderen.");
    await at("DELETE", `${T.vk}/${id}`);
    userCache.clear();
    return { ok: true };
  },

  adminOrders: async (_, u) => {
    mustAdmin(u);
    const records = await listAll(T.ord, { "fields[]": ORD_ADMIN, "sort[0][field]": "Aangemaakt", "sort[0][direction]": "desc" });
    return { records };
  },

  // Volledige order (voor het maken van de PDF als die nog niet bij de order staat)
  // Order tijdelijk aan een andere verkoper geven, of terugnemen ('naar' leeg)
  adminOverdragen: async ({ id, naar, tot }, u) => {
    mustAdmin(u);
    const r = await getOrder(u, id);
    const f = r.fields || {};
    let wn = { id: null, naam: null, tot: null };
    if (naar) {
      if (!isRec(naar)) throw new Fail(400, "bad_request", "Ongeldige verkoper.");
      if (naar === f[O.verkoperId]) throw new Fail(400, "bad_request", "Dit is al de verkoper van de order.");
      const v = (await list(T.vk, { filterByFormula: `RECORD_ID()=${str(naar)}`, maxRecords: 1, "fields[]": [VK.naam, VK.actief] }))[0]?.cellValuesByFieldId;
      if (!v || !v[VK.actief]) throw new Fail(400, "bad_request", "Deze verkoper bestaat niet of is niet actief.");
      tot = String(tot || "");
      if (tot && (!/^\d{4}-\d{2}-\d{2}$/.test(tot) || tot < vandaag())) throw new Fail(400, "bad_request", "Kies een einddatum vanaf vandaag, of laat hem leeg.");
      wn = { id: naar, naam: v[VK.naam] || "", tot: tot || null };
    } else if (!f[WN.id]) throw new Fail(400, "bad_request", "Deze order wordt niet waargenomen.");
    const regel = `${nlTijd()} · ${u.naam}: ${wn.id ? `tijdelijk overgedragen aan ${wn.naam}${wn.tot ? " t/m " + wn.tot : ""}` : `teruggenomen van ${f[WN.naam] || "waarnemer"}`}`;
    await at("PATCH", `${T.ord}/${id}`, { body: { typecast: true, fields: { [WN.id]: wn.id, [WN.naam]: wn.naam, [WN.tot]: wn.tot, [HIST.wijzigingen]: (regel + "\n" + (f[HIST.wijzigingen] || "")).trim().slice(0, 90000) } } });
    return { ok: true, waarnemer: wn };
  },
  // Order annuleren met reden, of weer herstellen
  adminAnnuleren: async ({ id, reden, herstel }, u) => {
    mustAdmin(u);
    const r = await getOrder(u, id);
    const f = r.fields || {}, status = f[O.status] || "Concept", exact = f.fld5HHPPO2QaKZMUn || "", mail = f.fld3DgCfcj4TUOwyw || "";
    const nietVerwerkt = exact === "Klaar voor Exact" || exact === "Fout";
    let velden, regel;
    if (herstel) {
      if (status !== "Geannuleerd") throw new Fail(400, "bad_request", "Deze order is niet geannuleerd.");
      const [st, ex] = String(f[ANN.vorige] || "").split("|");
      velden = { [O.status]: st === "Getekend" ? "Getekend" : "Concept", [ANN.info]: null, [ANN.vorige]: null };
      // Stond hij nog te wachten op Exact, dan opnieuw aanbieden
      if (ex === "Klaar voor Exact" || ex === "Fout") velden.fld5HHPPO2QaKZMUn = "Klaar voor Exact";
      regel = `${nlTijd()} · ${u.naam}: annulering teruggedraaid`;
    } else {
      if (status === "Geannuleerd") throw new Fail(400, "bad_request", "Deze order is al geannuleerd.");
      const waarom = String(reden || "").trim().slice(0, 500);
      if (!waarom) throw new Fail(400, "bad_request", "Vul de reden van annuleren in.");
      if (exact === "Bezig") throw new Fail(409, "bad_request", "Exact is nog bezig met deze order. Probeer het zo opnieuw.");
      velden = { [O.status]: "Geannuleerd", [ANN.info]: `${nlTijd()} · ${u.naam}: ${waarom}`, [ANN.vorige]: `${status}|${exact}` };
      if (nietVerwerkt) velden.fld5HHPPO2QaKZMUn = null;
      if (mail === "Klaar" || mail === "Fout") velden.fld3DgCfcj4TUOwyw = null;
      regel = `${nlTijd()} · ${u.naam}: geannuleerd (${waarom})`;
    }
    velden[HIST.wijzigingen] = (regel + "\n" + (f[HIST.wijzigingen] || "")).trim().slice(0, 90000);
    await at("PATCH", `${T.ord}/${id}`, { body: { typecast: true, fields: velden } });
    return { ok: true, status: velden[O.status], annulering: velden[ANN.info] || "", exact: "fld5HHPPO2QaKZMUn" in velden ? velden.fld5HHPPO2QaKZMUn || "" : exact };
  },
  adminOrder: async ({ id }, u) => {
    mustAdmin(u);
    const r = await getOrder(u, id);
    return { record: out({ ...r, fields: Object.fromEntries(ORD_READ.map(k => [k, r.fields?.[k]]).filter(([, v]) => v != null)) }) };
  },
};

export default async (req) => {
  if (req.method !== "POST") return json(405, { code: "method", message: "Alleen POST." });
  if (!process.env.AIRTABLE_TOKEN || !process.env.ACCESS_CODE) return json(500, { code: "config", message: "AIRTABLE_TOKEN of ACCESS_CODE ontbreekt in de Netlify-instellingen." });
  const ip = req.headers.get("x-nf-client-connection-ip") || "?";
  const f = fails.get(ip);
  if (f && f.n >= 15 && Date.now() - f.t < 10 * 60000) return json(429, { code: "too_many", message: "Te vaak een verkeerde code. Probeer het over 10 minuten opnieuw." });
  let u;
  try { u = await whoIs(req.headers.get("x-access-code")) }
  catch (e) { return json(e.status || 503, { code: e.code || "server_unavailable", message: e.message }) }
  if (!u) {
    const n = f && Date.now() - f.t < 10 * 60000 ? f.n + 1 : 1;
    fails.set(ip, { n, t: Date.now() });
    await new Promise(r => setTimeout(r, 400));
    return json(401, { code: "unauthorized", message: "Deze code klopt niet of is niet meer actief." });
  }
  fails.delete(ip);
  let body;
  try { body = await req.json() } catch { return json(400, { code: "bad_request", message: "Ongeldig verzoek." }) }
  const fn = Object.hasOwn(actions, String(body?.action)) ? actions[body.action] : null;
  if (!fn) return json(400, { code: "bad_request", message: "Onbekende actie." });
  try { return json(200, await fn(body.payload || {}, u)) }
  catch (e) {
    if (e instanceof Fail) return json(e.status, { code: e.code, message: e.message, ...e.extra });
    console.error(e);
    return json(500, { code: "server_error", message: "Er ging iets mis op de server." });
  }
};

export const config = { path: "/api" };
