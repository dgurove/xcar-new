#!/usr/bin/env node
/**
 * Рисунки SF Symbols для словаря значков `App\Support\Icon` (20.12.2026, владелец: «все значки на SF Symbols одной дверью»;
 * так же, как в админке dgurov.com, `scripts/admin-icons.mjs`). Платформа закрыта, значки Apple владелец решил брать.
 *
 * Источник — SF Symbols 7.2, отрисованные самой macOS, по символу SVG 32×32 (github.com/kingconan/android-sf-symbols-svg):
 * сетка у всех одна, размеры и толщины между собой как у Apple. Вырезы (стрелка поверх квадрата «Поделиться», второй человек
 * «Людей») там масками; здесь маска вырезается из контура булевой операцией (paper.js), и в кэш ложится плоский путь: значки
 * ходят ссылкой на спрайт `<use>`, а там Safari маску не рисует; плоский путь понимают и PDF (dompdf), и ярлыки PWA (sharp).
 *
 *   node scripts/sf-symbols.mjs            — докачать недостающие символы словаря и записать resources/icons/sf-symbols.json
 *   node scripts/sf-symbols.mjs --again    — пересобрать пути из сохранённых исходников (без сети)
 *
 * Какие символы нужны, говорит `php artisan icons:build --list`; дальше `php artisan icons:build` собирает значки из кэша.
 */
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
import paper from 'paper'

const ROOT = new URL('../', import.meta.url)
const CACHE = new URL('resources/icons/sf-symbols.json', ROOT)
const SOURCE = 'https://raw.githubusercontent.com/kingconan/android-sf-symbols-svg/HEAD/symbols/'

paper.setup(new paper.Size(32, 32))

/** SVG символа → исходник: контуры и маски (только `d`, остальное в выгрузке одинаковое) */
function parse(svg) {
    if (!/viewBox="0 0 32 32"/.test(svg)) throw new Error('не сетка 32')
    const masks = {}
    for (const m of svg.matchAll(/<mask id="([^"]+)"[^>]*>([\s\S]*?)<\/mask>/g)) {
        if (!/<rect[^>]*fill="white"/.test(m[2])) throw new Error('маска не белым прямоугольником')
        masks[m[1]] = [...m[2].matchAll(/<path fill="black" d="([^"]+)"/g)].map((p) => p[1])
        if (/<path(?![^>]*fill="black")/.test(m[2])) throw new Error('в маске не только чёрные пути')
    }
    const body = svg.replace(/<defs>[\s\S]*?<\/defs>/, '')
    // полупрозрачный слой (экран iphone) — оттенок многоцветного режима, в одноцветном значке его нет
    const paths = [...body.matchAll(/<path([^>]*)\/>/g)].filter(([, a]) => !/fill-opacity/.test(a)).map(([, a]) => {
        if (/transform|fill-rule|opacity|stroke/.test(a)) throw new Error(`путь с атрибутом: ${a.slice(0, 80)}`)
        const mask = a.match(/mask="url\(#([^)]+)\)"/)?.[1]
        return { d: a.match(/ d="([^"]+)"/)[1], cut: mask ? masks[mask] : [] }
    })
    if (!paths.length) throw new Error('нет контуров')
    return paths
}

const shape = (d) => new paper.CompoundPath({ pathData: d, insert: false })

/**
 * Оптический размер (20.12.2026, владелец: «в нижнем тулбаре как будто скачут значки по размеру»): выгрузка вписывает символ в сетку
 * по большей стороне, и широкий (конверт, кошелёк) выходит мельче квадратного. Множитель ровняет площадь рисунка с квадратным
 * символом (FIT_T в сетке 32), высокий выше соседей не растёт; пределы — FIT_MIN…FIT_MAX.
 */
const FIT_T = 25.6, FIT_MIN = 0.94, FIT_MAX = 1.16
function fit(d) {
    const b = shape(d).bounds
    const k = Math.min(FIT_T / Math.sqrt(b.width * b.height), FIT_T / b.height)
    return Math.round(Math.min(FIT_MAX, Math.max(FIT_MIN, k)) * 100) / 100
}

/**
 * Середина рисунка — в середину сетки (20.12.2026, владелец: «иконки в кнопках смещённые»): выгрузка ставит символ по линии
 * текста, и в круглой кнопке шеврон «‹» стоял на 2,3 единицы левее, «Поделиться» — на 1,1 ниже. Кнопка у нас всегда центрует
 * значок, поэтому середина рамки чернил — в (16, 16).
 */
function centered(item) {
    const c = item.bounds.center
    item.translate(new paper.Point(16 - c.x, 16 - c.y))
    return item
}

/** Исходник → один плоский путь: каждый контур минус свою маску, всё вместе, серединой в середину сетки */
function flatten(src) {
    let all = null
    for (const { d, cut } of src) {
        let item = shape(d)
        for (const c of cut) item = item.subtract(shape(c), { insert: false })
        all = all ? all.unite(item, { insert: false }) : item
    }
    const out = centered(all).getPathData(null, 2)
    if (!out) throw new Error('пустой путь')
    return out
}

const cache = existsSync(CACHE) ? JSON.parse(readFileSync(CACHE, 'utf8')) : {}
const again = process.argv.includes('--again')
const want = execFileSync('php', [new URL('artisan', ROOT).pathname, 'icons:build', '--list'], { encoding: 'utf8' }).split('\n').filter(Boolean)

let fetched = 0
async function load(name) {
    if (!cache[name]) {
        const r = await fetch(SOURCE + encodeURIComponent(name) + '.svg')
        if (!r.ok) throw new Error(`нет такого символа (${r.status})`)
        cache[name] = { src: parse(await r.text()) }
        fetched++
    }
    if (again || !cache[name].d) cache[name].d = flatten(cache[name].src)
    if (again || cache[name].fit === undefined) cache[name].fit = fit(cache[name].d)
    return cache[name].d
}

for (const name of want) {
    try {
        if (!name.includes('+')) {
            await load(name)
            continue
        }
        // составной: «a+b@dx» — второй символ сдвинут вправо на dx в сетке 32 (две галочки «прочитано»)
        let all = null
        for (const part of name.split('+')) {
            const [sym, dx = 0] = part.split('@')
            const item = shape(await load(sym))
            item.translate(new paper.Point(Number(dx), 0))
            all = all ? all.unite(item, { insert: false }) : item
        }
        const d = centered(all).getPathData(null, 2)
        cache[name] = { d, fit: fit(d) }
    } catch (e) {
        console.error(`${name}: ${e.message}`)
        process.exitCode = 1
    }
}
// лишнее (смысл сменил символ) — прочь: в кэше только нужное словарю и части составных
const keep = new Set(want.flatMap((n) => [n, ...n.split('+').map((p) => p.split('@')[0])]))
writeFileSync(CACHE, JSON.stringify(Object.fromEntries(Object.entries(cache).filter(([k]) => keep.has(k)).sort()), null, 0) + '\n')
console.log(`символов: ${want.length}, скачано: ${fetched}`)
