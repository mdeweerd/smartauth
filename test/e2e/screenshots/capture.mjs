// Screenshots of the user documentation (capdoc:USERDOC.md#Étape 2 bis), taken
// on the demonstration backend of cap-rel/dolibarr-module-tests (e2e:start
// --demo-only, data of test/e2e/fixtures.php), never on real data.
//
//   make screenshots-auto                 every screenshot
//   make screenshots-auto SHOTS="a b"     only the named ones
//
// Not a test: run by hand, it rewrites docs/users/screenshots/<name>.webp.
// Playwright comes from the shared release tools (RELEASE_TOOLS), already
// installed with Chromium for the wiki and the DoliStore uploads.

import { spawn, execFileSync } from 'node:child_process'
import { createRequire } from 'node:module'
import { mkdtempSync, rmSync, existsSync, readFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { createInterface } from 'node:readline'

const HERE = dirname(fileURLToPath(import.meta.url))
const ROOT = join(HERE, '..', '..', '..')
const OUT_DIR = join(ROOT, 'docs', 'users', 'screenshots')
// Wide enough for the token tables, which overflow 1440 px
const VIEWPORT = { width: 1680, height: 1000 }

// One file name = one page to reach; the alt text of docs/users/ is the
// specification each image is checked against.
// Module pages carry the menu of Tools > SmartAuth, as reached from the menu.
const TOOLS_MENU = 'mainmenu=tools&leftmenu=smartauth'

const SHOTS = [
	{ name: 'tableau-de-bord', path: () => `/custom/smartauth/index.php?${TOOLS_MENU}` },
	{ name: 'liste-jetons', path: () => `/custom/smartauth/auth_list.php?${TOOLS_MENU}` },
	{ name: 'liste-peripheriques', path: () => `/custom/smartauth/smartauthdevices_list.php?${TOOLS_MENU}` },
	{ name: 'liste-journaux', path: () => `/custom/smartauth/logs_list.php?${TOOLS_MENU}` },
	{ name: 'onglet-utilisateur', path: (users) => `/custom/smartauth/user_tab.php?id=${users.cmartin}&mainmenu=home&leftmenu=users` },
	{ name: 'configuration-parametres', path: () => '/custom/smartauth/admin/setup.php' },
	// Cut under the endpoints: the Dolibarr integration block below prints
	// the filesystem paths of the machine running the stage.
	{ name: 'configuration-oauth', path: () => '/custom/smartauth/admin/smartauth_oauth_setup.php', untilText: 'Endpoints OIDC' },
	{ name: 'creation-client-oauth', path: () => '/custom/smartauth/admin/smartauth_oauth_client_card.php?action=create' },
	{ name: 'configuration-geoip', path: () => '/custom/smartauth/admin/geoip.php' },
	{ name: 'activation-module', path: () => '/admin/modules.php?mode=common&search_keyword=smartauth' },
]

function loadPlaywright() {
	const tools = process.env.RELEASE_TOOLS
	if (!tools || !existsSync(join(tools, 'node_modules', 'playwright'))) {
		throw new Error(`Playwright not found: set RELEASE_TOOLS to the release tools checkout (got "${tools ?? ''}")`)
	}
	return createRequire(join(tools, 'package.json'))('playwright')
}

// Starts the demonstration backend and resolves, once its start line is
// printed, with the base URL, the admin account and the demo user ids read
// from its information file. The supervisor gives the test Dolibarr back on
// SIGTERM.
function startStage() {
	const child = spawn(join(ROOT, 'vendor', 'bin', 'dolibarr-module-tests'), ['e2e:start', '--demo-only'], { cwd: ROOT, stdio: ['ignore', 'pipe', 'inherit'] })
	const ready = new Promise((resolve, reject) => {
		const timer = setTimeout(() => reject(new Error('the backend did not start within 180 s')), 180000)
		const lines = createInterface({ input: child.stdout })
		lines.on('line', (line) => {
			let msg = null
			try {
				msg = JSON.parse(line)
			} catch {
				process.stderr.write(`backend: ${line}\n`)
				return
			}
			if (!msg || !msg.info) {
				process.stderr.write(`backend: ${line}\n`)
				return
			}
			clearTimeout(timer)
			try {
				const info = JSON.parse(readFileSync(msg.info, 'utf8'))
				const admin = info.accounts && info.accounts.admin
				if (!admin || !info.fixtures || !info.fixtures.users) {
					throw new Error(`no admin account or demo users in ${msg.info}`)
				}
				resolve({ url: info.base_url, login: admin.login, password: admin.password, users: info.fixtures.users })
			} catch (e) {
				reject(new Error(`unreadable backend information: ${e.message}`))
			}
		})
		child.on('exit', (code) => {
			clearTimeout(timer)
			reject(new Error(`the backend exited with code ${code} before being ready`))
		})
	})
	const stop = () => new Promise((resolve) => {
		if (child.exitCode !== null || child.signalCode !== null) {
			resolve()
			return
		}
		child.on('exit', (code) => {
			if (code !== 0) {
				console.error(`screenshots: the backend stopped with code ${code}, run vendor/bin/dolibarr-module-tests e2e:status`)
			}
			resolve()
		})
		child.kill('SIGTERM')
	})
	return { ready, stop }
}

async function login(page, stage) {
	await page.goto(`${stage.url}/index.php`, { waitUntil: 'load', timeout: 60000 })
	await page.fill('#username', stage.login)
	await page.fill('#password', stage.password)
	await Promise.all([
		page.waitForNavigation({ waitUntil: 'load', timeout: 60000 }),
		page.press('#password', 'Enter'),
	])
	if (await page.locator('#username').count()) {
		throw new Error('Dolibarr login failed')
	}
}

// Bottom of the table holding a cell with exactly this text
async function tableBottom(page, text) {
	return page.evaluate((wanted) => {
		const cell = [...document.querySelectorAll('td, th')].find((el) => el.textContent.trim() === wanted)
		const table = cell ? cell.closest('table') : null
		return table ? Math.ceil(table.getBoundingClientRect().bottom + window.scrollY) : 0
	}, text)
}

// Bottom of what is actually drawn in the right column: on a short page the
// document is as tall as the viewport and would leave a white band.
async function contentBottom(page) {
	return page.evaluate(() => {
		const root = document.querySelector('#id-right') || document.body
		let bottom = 0
		for (const el of root.querySelectorAll('*')) {
			const r = el.getBoundingClientRect()
			if (r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden') {
				bottom = Math.max(bottom, r.bottom + window.scrollY)
			}
		}
		return Math.ceil(bottom)
	})
}

async function capture(page, stage, shot, workDir) {
	const url = `${stage.url}${shot.path(stage.users)}`
	const response = await page.goto(url, { waitUntil: 'load', timeout: 60000 })
	if (!response || response.status() >= 400) {
		throw new Error(`${shot.name}: HTTP ${response ? response.status() : 'no response'} on ${url}`)
	}
	const text = await page.locator('body').innerText()
	const php = text.match(/(Fatal error|Parse error|Warning|Notice|Deprecated): .{0,160}/)
	if (php) {
		throw new Error(`${shot.name}: PHP message on the page: ${php[0]}`)
	}
	await page.evaluate(() => window.scrollTo(0, 0))
	let bottom = await contentBottom(page)
	if (shot.untilText) {
		bottom = await tableBottom(page, shot.untilText)
		if (bottom === 0) {
			throw new Error(`${shot.name}: no table with a "${shot.untilText}" cell to cut under`)
		}
	}
	const height = Math.min(bottom + 24, await page.evaluate(() => document.documentElement.scrollHeight))
	const png = join(workDir, `${shot.name}.png`)
	await page.screenshot({ path: png, fullPage: true, clip: { x: 0, y: 0, width: VIEWPORT.width, height } })
	const webp = join(OUT_DIR, `${shot.name}.webp`)
	execFileSync('cwebp', ['-quiet', '-q', '85', png, '-o', webp])
	console.log(`screenshots: ${shot.name}.webp (${VIEWPORT.width}x${height})`)
}

async function main() {
	const wanted = (process.env.SHOTS || process.argv.slice(2).join(' ')).split(/\s+/).filter(Boolean)
	const unknown = wanted.filter((n) => !SHOTS.some((s) => s.name === n))
	if (unknown.length) {
		throw new Error(`unknown screenshot(s): ${unknown.join(', ')}`)
	}
	const shots = wanted.length ? SHOTS.filter((s) => wanted.includes(s.name)) : SHOTS
	const { chromium } = loadPlaywright()

	const { ready, stop } = startStage()
	const workDir = mkdtempSync(join(tmpdir(), 'smartauth-shots-'))
	let browser = null
	try {
		const stage = await ready
		browser = await chromium.launch()
		const page = await browser.newPage({ viewport: VIEWPORT, locale: 'fr-FR' })
		await login(page, stage)
		for (const shot of shots) {
			await capture(page, stage, shot, workDir)
		}
	} finally {
		if (browser) {
			await browser.close()
		}
		rmSync(workDir, { recursive: true, force: true })
		await stop()
	}
}

main().catch((e) => {
	console.error(`screenshots: ${e.message}`)
	process.exit(1)
})
