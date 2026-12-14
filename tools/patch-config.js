// Per-patch hand config for genpatch.js and the symbol anchors resolved at runtime.
module.exports = {
	editor: {
		symbols: {
			XF: '\\(0,[\\w$]+\\.createElement\\)\\(([\\w$]+),\\{onBack:[\\w$]+,showDateFilter:!1\\}\\)',
			y_: '\\(([\\w$]+),\\{settings:[\\w$]+\\.settings\\.product\\}\\)',
			el: '\\(0,([\\w$]+)\\.createElement\\)\\("div",\\{className:"wcf-checkout-products"\\}',
		},
		patches: {
			// 1: header banner (CartFlows' own "You're on CartFlows Free" notice). Left as it is in the public add-on.
			1: { skip: true },
			// Checkout "Products" tab: render our product options section instead of the Pro upsell.
			12: { beforeFrom: 'const s=r["wcf-checkout-products"]' },
			// Product Options sidebar section.
			13: { beforeFrom: 'const[{step_id:e,flow_id:t,options:n,page_settings:r}', outer: { y_: 'SYM:y_', i: 'SYM:el' } },
			// Step analytics in the funnel editor.
			18: { outer: { s: 'cap:i', XF: 'SYM:XF' }, locals: true },
			19: { beforeFrom: 'TQ=function' },
		},
	},
	settings: {
		symbols: {
			el: '\\(0,([\\w$]+)\\.createElement\\)\\("div",\\{className:"p-6 rounded-xl bg-background-primary overflow-hidden shadow-sm flex flex-col gap-3 justify-center h-full"\\}',
			i18n: '\\(0,([\\w$]+)\\.__\\)\\("All Funnels","cartflows"\\)',
			useAnalytics: 'const\\[\\{analyticsData:[\\w$]+\\}\\]=([\\w$]+)\\(\\)',
			LineChart: '\\(0,[\\w$]+\\.createElement\\)\\(([\\w$]+),\\{data:[\\w$]+,dataKeys:\\["revenue"\\]',
			stroke: 'colors:\\[\\{stroke:([\\w$]+)\\}\\]',
			fmtNumber: 'dataKeys:\\["orders"\\],[^()]*?yAxisTickFormatter:([\\w$]+)',
			fmtMoney: 'dataKeys:\\["revenue"\\],[^()]*?yAxisTickFormatter:([\\w$]+)',
			Header: '\\(0,[\\w$]+\\.createElement\\)\\(([\\w$]+),[\\w$]+\\),\\(0,[\\w$]+\\.createElement\\)\\("div",\\{className:"p-2 flex flex-col gap-2 bg-background-secondary rounded-lg"\\}',
			StatCard: '\\(([\\w$]+),\\{key:[\\w$]+\\.graphType,item:',
			Title: '\\(([\\w$]+),\\{tag:"h3",size:"md",title:\\(0,[\\w$]+\\.__\\)\\("Welcome to CartFlows!"',
			FunnelTable: '([\\w$]+)=\\(\\{dummy_data_type:',
			ProductTable: '([\\w$]+)=\\(\\)=>\\{const [\\w$]+="undefined"!=typeof cartflows_admin&&cartflows_admin\\?\\.woo_currency\\|\\|"\\$",[\\w$]+=\\[\\{id:1,',
			OptinTable: '([\\w$]+)=\\(\\)=>\\(0,[\\w$]+\\.createElement\\)\\([\\w$]+,\\{[^{}]*\\},\\(0,[\\w$]+\\.createElement\\)\\([\\w$]+\\.Head,[\\s\\S]{0,1200}?"Newsletter Signup Flow"',
		},
		patches: {
			// 1: same header banner on the settings screens.
			1: { skip: true },
			// Dashboard: views / offer revenue graphs.
			2: { outer: { d: 'SYM:useAnalytics', a: 'SYM:el', TO: 'SYM:LineChart', OO: 'SYM:stroke', LO: 'SYM:fmtNumber', zO: 'SYM:fmtMoney' }, locals: true },
			// Funnel table takes real rows.
			4: { locals: true },
			5: { locals: true, outer: { z: 'SYM:i18n' } },
			6: { locals: true },
			7: { locals: true },
			8: { locals: true },
			9: { locals: true },
			11: { outer: { zZ: 'SYM:FunnelTable' } },
			// Real analytics pages (Funnels / Conversions / Opt-ins).
			16: { outer: { z: 'SYM:i18n', i: 'SYM:el', a: 'SYM:el', ZG: 'SYM:Header', BG: 'SYM:StatCard', TO: 'SYM:LineChart', OO: 'SYM:stroke', zO: 'SYM:fmtMoney', LO: 'SYM:fmtNumber', _h: 'SYM:Title', zZ: 'SYM:FunnelTable', PZ: 'SYM:ProductTable', RZ: 'SYM:OptinTable' }, locals: true },
		},
	},
};
