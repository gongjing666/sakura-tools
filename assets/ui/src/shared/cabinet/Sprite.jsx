/**
 * 文件柜图标集：从前台骨架的 SVG sprite 原样搬过来。
 *
 * 图标用 <use href="#sufm-i-*"> 引用，所以 symbol 必须挂在同一个文档里；
 * 这个组件只负责把它们渲染一次。
 *
 * @package Sakura_Image_Optimizer
 */

const SYMBOLS = [
	{
		id: 'folder',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M5 4h4l3 3h7a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2' },
		],
	},
	{
		id: 'folder-plus',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M12 19H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h4l3 3h7a2 2 0 0 1 2 2v3.5' },
			{ c: 'path', d: 'M16 19h6' },
			{ c: 'path', d: 'M19 16v6' },
		],
	},
	{
		id: 'upload',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2' },
			{ c: 'path', d: 'M7 9l5-5 5 5' },
			{ c: 'path', d: 'M12 4v12' },
		],
	},
	{
		id: 'search',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'circle', cx: '10', cy: '10', r: '7' },
			{ c: 'path', d: 'M21 21l-6-6' },
		],
	},
	{
		id: 'list',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M9 6h11' },
			{ c: 'path', d: 'M9 12h11' },
			{ c: 'path', d: 'M9 18h11' },
			{ c: 'path', d: 'M5 6h.01' },
			{ c: 'path', d: 'M5 12h.01' },
			{ c: 'path', d: 'M5 18h.01' },
		],
	},
	{
		id: 'grid',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M5 5h.01' },
			{ c: 'path', d: 'M12 5h.01' },
			{ c: 'path', d: 'M19 5h.01' },
			{ c: 'path', d: 'M5 12h.01' },
			{ c: 'path', d: 'M12 12h.01' },
			{ c: 'path', d: 'M19 12h.01' },
			{ c: 'path', d: 'M5 19h.01' },
			{ c: 'path', d: 'M12 19h.01' },
			{ c: 'path', d: 'M19 19h.01' },
		],
	},
	{
		id: 'dots',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M5 12h.01' },
			{ c: 'path', d: 'M12 12h.01' },
			{ c: 'path', d: 'M19 12h.01' },
		],
	},
	{
		id: 'chevron-right',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M9 6l6 6-6 6' },
		],
	},
	{
		id: 'chevron-down',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M6 9l6 6 6-6' },
		],
	},
	{
		id: 'file-text',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M14 3v4a1 1 0 0 0 1 1h4' },
			{ c: 'path', d: 'M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2z' },
			{ c: 'path', d: 'M9 9h1' },
			{ c: 'path', d: 'M9 13h6' },
			{ c: 'path', d: 'M9 17h6' },
		],
	},
	{
		id: 'x',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M18 6L6 18' },
			{ c: 'path', d: 'M6 6l12 12' },
		],
	},
	{
		id: 'trash',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M4 7h16' },
			{ c: 'path', d: 'M10 11v6' },
			{ c: 'path', d: 'M14 11v6' },
			{ c: 'path', d: 'M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-12' },
			{ c: 'path', d: 'M9 7V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3' },
		],
	},
	{
		id: 'download',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2' },
			{ c: 'path', d: 'M7 11l5 5 5-5' },
			{ c: 'path', d: 'M12 4v12' },
		],
	},
	{
		id: 'external',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M12 6H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6' },
			{ c: 'path', d: 'M11 13l9-9' },
			{ c: 'path', d: 'M15 4h5v5' },
		],
	},
	{
		id: 'move',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M18 9l3 3-3 3' },
			{ c: 'path', d: 'M15 12h6' },
			{ c: 'path', d: 'M6 9l-3 3 3 3' },
			{ c: 'path', d: 'M3 12h6' },
			{ c: 'path', d: 'M9 18l3 3 3-3' },
			{ c: 'path', d: 'M12 15v6' },
			{ c: 'path', d: 'M15 6l-3-3-3 3' },
			{ c: 'path', d: 'M12 3v6' },
		],
	},
	{
		id: 'check',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M5 12l5 5 10-10' },
		],
	},
	{
		id: 'cloud',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M6.657 18C4.085 18 2 15.993 2 13.517c0-2.475 2.085-4.482 4.657-4.482.393-1.762 1.794-3.2 3.675-3.773 1.88-.572 3.956-.193 5.444 1 1.488 1.19 2.162 3.007 1.77 4.769h.99c1.913 0 3.464 1.56 3.464 3.486C22 16.44 20.449 18 18.535 18H6.657' },
		],
	},
	{
		id: 'shield',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M12 3a12 12 0 0 0 8.5 3 12 12 0 0 1-8.5 15 12 12 0 0 1-8.5-15 12 12 0 0 0 8.5-3' },
			{ c: 'path', d: 'M12 11h.01' },
			{ c: 'path', d: 'M12 12v2.5' },
		],
	},
	{
		id: 'refresh',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M20 11a8.1 8.1 0 0 0-15.5-2M4 5v4h4' },
			{ c: 'path', d: 'M4 13a8.1 8.1 0 0 0 15.5 2M20 19v-4h-4' },
		],
	},
	{
		id: 'arrow-left',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M5 12h14' },
			{ c: 'path', d: 'M5 12l6 6' },
			{ c: 'path', d: 'M5 12l6-6' },
		],
	},
	{
		id: 'clock',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'circle', cx: '12', cy: '12', r: '9' },
			{ c: 'path', d: 'M12 7v5l3 3' },
		],
	},
	{
		id: 'pie',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'path', d: 'M12 3a9 9 0 1 0 9 9h-9z' },
			{ c: 'path', d: 'M12 3v9h9' },
		],
	},
	{
		id: 'calendar',
		viewBox: '0 0 24 24',
		shapes: [
			{ c: 'rect', x: '3', y: '5', width: '18', height: '16', rx: '2' },
			{ c: 'path', d: 'M8 3v4' },
			{ c: 'path', d: 'M16 3v4' },
			{ c: 'path', d: 'M3 10h18' },
		],
	},
];

/**
 * 图标 sprite。
 *
 * @return {JSX.Element} Sprite 元素。
 */
export default function Sprite() {
	return (
		<svg className="sufm-sprite" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
			{ SYMBOLS.map( ( symbol ) => (
				<symbol key={ symbol.id } id={ 'sufm-i-' + symbol.id } viewBox={ symbol.viewBox }>
					{ symbol.shapes.map( ( shape, index ) => {
						const key = symbol.id + '-' + index;

						if ( 'circle' === shape.c ) {
							return <circle key={ key } cx={ shape.cx } cy={ shape.cy } r={ shape.r } />;
						}

						if ( 'rect' === shape.c ) {
							return <rect key={ key } x={ shape.x } y={ shape.y } width={ shape.width } height={ shape.height } rx={ shape.rx } />;
						}

						return <path key={ key } d={ shape.d } />;
					} ) }
				</symbol>
			) ) }
		</svg>
	);
}
