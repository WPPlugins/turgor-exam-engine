import { __ } from '@wordpress/i18n';

/**
 * The formula popup's palette. `#?` is a MathLive placeholder: inserting
 * \frac{#?}{#?} leaves two boxes to fill in. Every entry must render in
 * KaTeX (studio/test/formulas.test.js checks), because KaTeX draws them for
 * students.
 */
export const PALETTE = [
	{
		name: 'basic',
		label: __( 'Basic', 'turgor-exam-engine' ),
		items: [
			{
				name: __( 'Fraction', 'turgor-exam-engine' ),
				latex: '\\frac{#?}{#?}',
			},
			{ name: __( 'Power', 'turgor-exam-engine' ), latex: '#?^{#?}' },
			{ name: __( 'Subscript', 'turgor-exam-engine' ), latex: '#?_{#?}' },
			{
				name: __( 'Square root', 'turgor-exam-engine' ),
				latex: '\\sqrt{#?}',
			},
			{
				name: __( 'Root', 'turgor-exam-engine' ),
				latex: '\\sqrt[#?]{#?}',
			},
			{
				name: __( 'Brackets', 'turgor-exam-engine' ),
				latex: '\\left(#?\\right)',
			},
			{
				name: __( 'Square brackets', 'turgor-exam-engine' ),
				latex: '\\left[#?\\right]',
			},
			{
				name: __( 'Absolute value', 'turgor-exam-engine' ),
				latex: '\\left|#?\\right|',
			},
		],
		ready: [
			{
				name: __( 'Quadratic formula', 'turgor-exam-engine' ),
				latex: 'x=\\frac{-b\\pm\\sqrt{b^2-4ac}}{2a}',
			},
		],
	},
	{
		name: 'symbols',
		label: __( 'Symbols', 'turgor-exam-engine' ),
		items: [
			[ '\\alpha', __( 'Alpha', 'turgor-exam-engine' ) ],
			[ '\\beta', __( 'Beta', 'turgor-exam-engine' ) ],
			[ '\\gamma', __( 'Gamma', 'turgor-exam-engine' ) ],
			[ '\\delta', __( 'Delta', 'turgor-exam-engine' ) ],
			[ '\\theta', __( 'Theta', 'turgor-exam-engine' ) ],
			[ '\\lambda', __( 'Lambda', 'turgor-exam-engine' ) ],
			[ '\\mu', __( 'Mu', 'turgor-exam-engine' ) ],
			[ '\\pi', __( 'Pi', 'turgor-exam-engine' ) ],
			[ '\\sigma', __( 'Sigma', 'turgor-exam-engine' ) ],
			[ '\\omega', __( 'Omega', 'turgor-exam-engine' ) ],
			[ '\\Delta', __( 'Capital delta', 'turgor-exam-engine' ) ],
			[ '\\Omega', __( 'Capital omega', 'turgor-exam-engine' ) ],
			[ '\\pm', __( 'Plus or minus', 'turgor-exam-engine' ) ],
			[ '\\le', __( 'Less than or equal to', 'turgor-exam-engine' ) ],
			[ '\\ge', __( 'Greater than or equal to', 'turgor-exam-engine' ) ],
			[ '\\ne', __( 'Not equal to', 'turgor-exam-engine' ) ],
			[
				'\\approx',
				__( 'Approximately equal to', 'turgor-exam-engine' ),
			],
			[ '\\infty', __( 'Infinity', 'turgor-exam-engine' ) ],
			[ '\\to', __( 'Tends to', 'turgor-exam-engine' ) ],
			[
				'\\rightleftharpoons',
				__( 'Equilibrium', 'turgor-exam-engine' ),
			],
			[ '\\times', __( 'Times', 'turgor-exam-engine' ) ],
			[ '\\div', __( 'Divided by', 'turgor-exam-engine' ) ],
			[ '\\cdot', __( 'Dot', 'turgor-exam-engine' ) ],
			[ '^{\\circ}', __( 'Degree', 'turgor-exam-engine' ) ],
		].map( ( [ latex, name ] ) => ( { name, latex } ) ),
		ready: [],
	},
	{
		name: 'calculus',
		label: __( 'Calculus', 'turgor-exam-engine' ),
		items: [
			{
				name: __( 'Integral', 'turgor-exam-engine' ),
				latex: '\\int #?\\,d#?',
			},
			{
				name: __( 'Definite integral', 'turgor-exam-engine' ),
				latex: '\\int_{#?}^{#?} #?\\,d#?',
			},
			{
				name: __( 'Sum', 'turgor-exam-engine' ),
				latex: '\\sum_{#?}^{#?} #?',
			},
			{
				name: __( 'Limit', 'turgor-exam-engine' ),
				latex: '\\lim_{#?\\to #?} #?',
			},
			{
				name: __( 'Derivative', 'turgor-exam-engine' ),
				latex: '\\frac{d#?}{d#?}',
			},
			{
				name: __( 'Partial derivative', 'turgor-exam-engine' ),
				latex: '\\frac{\\partial #?}{\\partial #?}',
			},
		],
		ready: [
			{
				name: __( 'Power rule', 'turgor-exam-engine' ),
				latex: '\\frac{d}{dx}x^n=nx^{n-1}',
			},
			{
				name: __( 'Standard limit', 'turgor-exam-engine' ),
				latex: '\\lim_{x\\to 0}\\frac{\\sin x}{x}=1',
			},
		],
	},
	{
		name: 'matrices',
		label: __( 'Matrices and vectors', 'turgor-exam-engine' ),
		items: [
			{
				name: __( 'Matrix', 'turgor-exam-engine' ),
				latex: '\\begin{pmatrix}#?&#?\\\\#?&#?\\end{pmatrix}',
			},
			{
				name: __( 'Determinant', 'turgor-exam-engine' ),
				latex: '\\begin{vmatrix}#?&#?\\\\#?&#?\\end{vmatrix}',
			},
			{ name: __( 'Vector', 'turgor-exam-engine' ), latex: '\\vec{#?}' },
			{
				name: __( 'Unit vector', 'turgor-exam-engine' ),
				latex: '\\hat{#?}',
			},
			{
				name: __( 'Bar', 'turgor-exam-engine' ),
				latex: '\\overline{#?}',
			},
		],
		ready: [
			{
				name: __( '2×2 determinant', 'turgor-exam-engine' ),
				latex: '\\begin{vmatrix}a&b\\\\c&d\\end{vmatrix}=ad-bc',
			},
		],
	},
	{
		name: 'physics',
		label: __( 'Physics', 'turgor-exam-engine' ),
		items: [
			{ name: __( 'Vector', 'turgor-exam-engine' ), latex: '\\vec{#?}' },
			{ name: 'i', latex: '\\hat{i}' },
			{ name: 'j', latex: '\\hat{j}' },
			{ name: 'k', latex: '\\hat{k}' },
			{ name: 'ħ', latex: '\\hbar' },
			{
				name: __( 'Change in', 'turgor-exam-engine' ),
				latex: '\\Delta #?',
			},
			{ name: 'ε₀', latex: '\\varepsilon_0' },
			{ name: 'μ₀', latex: '\\mu_0' },
			{ name: 'k_B', latex: 'k_B' },
			{ name: 'N_A', latex: 'N_A' },
		],
		ready: [
			{
				name: __( 'Equations of motion', 'turgor-exam-engine' ),
				latex: 's=ut+\\frac{1}{2}at^2',
			},
			{
				name: __( 'Final velocity', 'turgor-exam-engine' ),
				latex: 'v^2=u^2+2as',
			},
			{ name: __( 'Ideal gas', 'turgor-exam-engine' ), latex: 'PV=nRT' },
		],
	},
	{
		name: 'chemistry',
		label: __( 'Chemistry', 'turgor-exam-engine' ),
		items: [
			{ name: '→', latex: '\\rightarrow' },
			{ name: '⇌', latex: '\\rightleftharpoons' },
			{
				name: __( 'Arrow with condition', 'turgor-exam-engine' ),
				latex: '\\xrightarrow{#?}',
			},
			{ name: '(s)', latex: '\\mathrm{(s)}' },
			{ name: '(l)', latex: '\\mathrm{(l)}' },
			{ name: '(g)', latex: '\\mathrm{(g)}' },
			{ name: '(aq)', latex: '\\mathrm{(aq)}' },
			{
				name: __( 'Positive charge', 'turgor-exam-engine' ),
				latex: '^{#?+}',
			},
			{
				name: __( 'Negative charge', 'turgor-exam-engine' ),
				latex: '^{#?-}',
			},
			{
				name: __( 'Isotope', 'turgor-exam-engine' ),
				latex: '{}^{#?}_{#?}\\mathrm{#?}',
			},
		],
		ready: [
			{
				name: __( 'Henderson-Hasselbalch', 'turgor-exam-engine' ),
				latex: '\\mathrm{pH}=\\mathrm{p}K_a+\\log\\frac{[\\mathrm{A^-}]}{[\\mathrm{HA}]}',
			},
			{
				name: __( 'Michaelis-Menten', 'turgor-exam-engine' ),
				latex: 'v=\\frac{V_{\\max}[S]}{K_m+[S]}',
			},
			{
				name: __( 'Nernst equation', 'turgor-exam-engine' ),
				latex: 'E=E^\\circ-\\frac{RT}{nF}\\ln Q',
			},
		],
	},
];

export function previewLatex( latex ) {
	return latex.replace( /#\?/g, '\\square' );
}
