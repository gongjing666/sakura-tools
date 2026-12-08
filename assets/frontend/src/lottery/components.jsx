/**
 * Static pieces of the lottery page: notices, profile strip, tabs and the
 * sidebar boxes. Markup mirrors the legacy template so lottery.css applies
 * without visual changes.
 */

import { memo, useState } from 'react';

export function Notice( { preview, activityOpen, strings } ) {
	if ( preview ) {
		return (
			<div className="sakura-lottery-notice is-preview" role="status">
				<i className="fa fa-eye" aria-hidden="true" />
				<span>{ strings.previewNotice }</span>
			</div>
		);
	}

	if ( ! activityOpen ) {
		return (
			<div className="sakura-lottery-notice" role="status">
				<i className="fa fa-clock-o" aria-hidden="true" />
				<span>{ strings.closedNotice }</span>
			</div>
		);
	}

	return null;
}

export function Avatar( { src, fallback, alt = '', size = 54, guest = false } ) {
	const [ stage, setStage ] = useState( 0 );
	const url = 0 === stage ? src : 1 === stage ? fallback : '';

	if ( guest || ! url ) {
		return (
			<span
				className="sakura-lottery-profile-avatar sakura-lottery-guest-avatar"
				style={ { width: size, height: size } }
			>
				<i className="fa fa-user-o" aria-hidden="true" />
			</span>
		);
	}

	return (
		<img
			className="sakura-lottery-profile-avatar"
			src={ url }
			alt={ alt }
			width={ size }
			height={ size }
			decoding="async"
			onError={ () => setStage( ( current ) => current + 1 ) }
		/>
	);
}

export function ProfileStrip( { loggedIn, user, assets, totalUsed, freeLeft, strings } ) {
	return (
		<section className="sakura-lottery-profile-strip" aria-label="用户游戏信息">
			<div className="sakura-lottery-profile-main">
				<Avatar
					src={ user.avatar }
					fallback={ user.avatar_fallback }
					alt={ user.name || '' }
					guest={ ! loggedIn }
				/>
				<div>
					<h1>{ loggedIn ? user.greeting : user.greeting }</h1>
					<p>{ user.subtitle }</p>
				</div>
			</div>
			<div className="sakura-lottery-profile-stat">
				<span className="sakura-lottery-profile-stat-label">{ strings.assetPoints }</span>
				<span className="sakura-lottery-profile-stat-value">
					<strong data-asset="points">{ Number( assets.points || 0 ).toLocaleString() }</strong>
					<small>{ strings.unitPoints }</small>
				</span>
			</div>
			<div className="sakura-lottery-profile-stat">
				<span className="sakura-lottery-profile-stat-label">{ strings.assetBalance }</span>
				<span className="sakura-lottery-profile-stat-value">
					<strong data-asset="balance">{ Number( assets.balance || 0 ).toFixed( 2 ) }</strong>
					<small>{ strings.unitYuan }</small>
				</span>
			</div>
			<div className="sakura-lottery-profile-stat">
				<span className="sakura-lottery-profile-stat-label">{ strings.todayUsed }</span>
				<span className="sakura-lottery-profile-stat-value">
					<strong data-today-total-used>{ Number( totalUsed || 0 ) }</strong>
					<small>{ strings.unitTimes }</small>
				</span>
			</div>
			<div className="sakura-lottery-profile-stat is-accent">
				<span className="sakura-lottery-profile-stat-label">{ strings.freeLeft }</span>
				<span className="sakura-lottery-profile-stat-value">
					<strong data-free-left>{ Number( freeLeft || 0 ) }</strong>
					<small>{ strings.unitTimes }</small>
				</span>
			</div>
		</section>
	);
}

export function PageIntro( { title, notice, strings } ) {
	return (
		<header className="sakura-lottery-page-intro">
			<div>
				<h2>{ title || '幸运游乐场' }</h2>
				<p>{ notice }</p>
			</div>
			<span>{ strings.resetNote }</span>
		</header>
	);
}

export function GameTabs( { games, meta, active, phase, onSelect } ) {
	function onKeyDown( event ) {
		if ( 'idle' !== phase ) {
			return;
		}

		const current = games.indexOf( active );
		let next = current;

		if ( 'ArrowRight' === event.key ) {
			next = ( current + 1 ) % games.length;
		} else if ( 'ArrowLeft' === event.key ) {
			next = ( current - 1 + games.length ) % games.length;
		} else if ( 'Home' === event.key ) {
			next = 0;
		} else if ( 'End' === event.key ) {
			next = games.length - 1;
		} else {
			return;
		}

		event.preventDefault();
		onSelect( games[ next ] );
		window.requestAnimationFrame( () => {
			document.getElementById( 'sakura-lottery-tab-' + games[ next ] )?.focus();
		} );
	}

	return (
		<nav className="sakura-lottery-game-tabs" aria-label="玩法切换" role="tablist" onKeyDown={ onKeyDown }>
			{ games.map( ( game ) => {
				const isActive = game === active;

				return (
					<button
						key={ game }
						id={ 'sakura-lottery-tab-' + game }
						type="button"
						className={ 'sakura-lottery-game-tab' + ( isActive ? ' is-active' : '' ) }
						role="tab"
						aria-selected={ isActive ? 'true' : 'false' }
						aria-controls={ 'sakura-lottery-panel-' + game }
						tabIndex={ isActive ? 0 : -1 }
						data-game-tab={ game }
						disabled={ 'idle' !== phase }
						onClick={ () => onSelect( game ) }
					>
						<i className={ 'fa ' + ( meta[ game ]?.icon || 'fa-gift' ) } aria-hidden="true" />
						<span>{ meta[ game ]?.label || game }</span>
					</button>
				);
			} ) }
		</nav>
	);
}

export function CostNote( { game, cost, note, freeLeft } ) {
	return (
		<div
			className="sakura-lottery-cost-box"
			data-cost-note
			data-cost-type={ cost?.type || 'none' }
			data-cost-amount={ String( cost?.amount || 0 ) }
		>
			<span data-cost-label>{ note?.label || '' }</span>
			<strong data-usage-game={ game } data-free-left-value={ String( freeLeft ?? 0 ) }>
				{ note?.value || '' }
			</strong>
		</div>
	);
}

export function PoolOverview( { categories, strings } ) {
	return (
		<div className="sakura-lottery-pool-overview">
			<h4>{ strings.poolOverview }</h4>
			<ul>
				<li><span>{ strings.poolPoints }</span><b>{ categories.points } { strings.unitItems }</b></li>
				<li><span>{ strings.poolBalance }</span><b>{ categories.balance } { strings.unitItems }</b></li>
				<li><span>{ strings.poolOther }</span><b>{ categories.other } { strings.unitItems }</b></li>
				<li><span>{ strings.poolNone }</span><b>{ categories.none } { strings.unitItems }</b></li>
			</ul>
		</div>
	);
}

export function SafetyTip( { strings } ) {
	return (
		<div className="sakura-lottery-safe-tip">
			<i className="fa fa-shield" aria-hidden="true" />
			<span>{ strings.safetyTip }</span>
		</div>
	);
}

export function SectionHeading( { title, hint, action } ) {
	return (
		<div className="sakura-lottery-section-heading">
			{ hint ? (
				<div>
					<h2>{ title }</h2>
					<span>{ hint }</span>
				</div>
			) : (
				<h2>{ title }</h2>
			) }
			{ action || null }
		</div>
	);
}

/*
 * 首屏以下的静态卡片。它们只吃字符串与 payload 里的固定数据，toast、phase、
 * 切换玩法都不该让它们重渲染；memo 的浅比较成立的前提是 props 里没有每次渲染
 * 新建的对象——strings 由 App 的 useMemo 稳定，其余都是 payload 的原始引用。
 */

export const RulesCard = memo( function RulesCard( { title, html } ) {
	return (
		<section className="sakura-lottery-section-card sakura-lottery-rules">
			<SectionHeading title={ title } />
			<div className="sakura-lottery-rule-content" dangerouslySetInnerHTML={ { __html: html || '' } } />
		</section>
	);
} );

export const PrizeShowcaseCard = memo( function PrizeShowcaseCard( { title, hint, empty, prizes } ) {
	const list = prizes || [];

	return (
		<section className="sakura-lottery-section-card sakura-lottery-prize-showcase">
			<SectionHeading title={ title } hint={ hint } />
			<div className="sakura-lottery-prize-list">
				{ list.length ? (
					list.map( ( prize, index ) => (
						<article key={ prize.name + '-' + index }>
							{ prize.image ? (
								<img src={ prize.image } alt="" loading="lazy" decoding="async" />
							) : (
								<span className="sakura-lottery-prize-icon">
									<i className="fa fa-gift" aria-hidden="true" />
								</span>
							) }
							<strong>{ prize.name }</strong>
							<small>{ prize.type_label }</small>
							{ prize.stock ? <span className="sakura-lottery-prize-stock">{ prize.stock }</span> : null }
						</article>
					) )
				) : (
					<div className="sakura-lottery-empty-line">{ empty }</div>
				) }
			</div>
		</section>
	);
} );

export const ProbabilityDisclosureCard = memo( function ProbabilityDisclosureCard( {
	strings,
	games,
	meta,
	probabilities,
} ) {
	return (
		<section className="sakura-lottery-section-card sakura-lottery-probability-disclosure" aria-labelledby="sakura-lottery-probability-title">
			<div className="sakura-lottery-section-heading">
				<div>
					<span className="sakura-lottery-eyebrow">LIVE PROBABILITY</span>
					<h2 id="sakura-lottery-probability-title">{ strings.probabilityTitle }</h2>
				</div>
				<span>{ strings.probabilityHint }</span>
			</div>
			<div className="sakura-lottery-probability-games">
				{ games.map( ( game ) => (
					<div key={ game } className="sakura-lottery-probability-game">
						<h3>{ meta[ game ]?.label || game }</h3>
						<ul>
							{ probabilities[ game ].length ? (
								probabilities[ game ].map( ( row, index ) => (
									<li key={ row.name + '-' + index }>
										<span>{ row.name }</span>
										<b>{ row.percent }</b>
									</li>
								) )
							) : (
								<li><span>{ strings.probabilityEmpty }</span><b>0%</b></li>
							) }
						</ul>
					</div>
				) ) }
			</div>
			<p className="sakura-lottery-probability-note">{ strings.probabilityNote }</p>
		</section>
	);
} );
