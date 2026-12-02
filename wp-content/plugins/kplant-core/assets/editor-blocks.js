/**
 * kplant 자동 블록의 편집기 등록(대표 2026-11-27 "편집화면에서도 실제 모양이 보이게") — src/EditorBlocks.php 가 목록(window.kplantEditorBlocks)을 넘긴다.
 * 편집 화면 = ServerSideRender(REST block-renderer)로 홈페이지와 같은 HTML(테마 site.css 가 편집기 안에도 실린다). 글자를 고칠 칸은 없고(값은 설정·
 * 한국어 원천에서), 미리보기 안의 링크·단추는 눌리지 않는다. 저장 형식은 그대로(save = null — 동적 블록 주석만).
 * 잠금을 풀 수 없는 계정(직원)에게는 lock 기본값 {move, remove} — 기본값은 저장 때 쓰이지 않아 본문 글자가 바뀌지 않는다.
 * 빌드 없이 워드프레스 전역(wp.*)만 쓴다.
 */
( function ( wp, data ) {
	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.serverSideRender || ! data || ! data.blocks ) {
		return;
	}
	var el = wp.element.createElement;
	var SSR = wp.serverSideRender;
	var Disabled = wp.components && wp.components.Disabled;
	var useBlockProps = wp.blockEditor && wp.blockEditor.useBlockProps;
	var useSelect = wp.data && wp.data.useSelect;
	// 직원 기본 잠금 — 표식 키(kplantDefault)로 관리자가 적어 둔 {move, remove} 잠금과 구별(같은 값이면 저장 때 지워진다). 얼려서 공유.
	var LOCK = Object.freeze( { move: true, remove: true, kplantDefault: true } );
	// 미리보기로 보내지 않는 속성(블록 잠금·연결 — 서버 렌더와 무관).
	var SKIP = [ 'lock', 'metadata' ];

	function Empty() {
		return el( 'p', { className: 'kplant-ssr-empty' }, data.empty );
	}

	function plain( value ) {
		return value && ! Array.isArray( value ) && 'object' === typeof value ? value : {};
	}

	Object.keys( data.blocks ).forEach( function ( name ) {
		if ( wp.blocks.getBlockType( name ) ) {
			return;
		}
		var def = data.blocks[ name ] || {};
		var serverAttributes = plain( def.attributes );
		var attributes = Object.assign( {}, serverAttributes );
		// 서버 정의(supports·분류)를 그대로 두고 덧붙이기만 — 덮어쓰면 기존 본문의 className 등이 편집기 저장 때 빠진다(agy Neon P1).
		var supports = Object.assign( {}, plain( def.supports ), { html: false } );
		if ( data.lock ) {
			attributes.lock = { type: 'object', default: LOCK };
			supports.inserter = false; // 직원은 새로 넣지 않는다(넣는 즉시 잠겨 지울 수 없게 되는 함정 방지).
		}
		wp.blocks.registerBlockType( name, {
			apiVersion: 3,
			title: def.title || name,
			category: def.category || 'theme',
			icon: 'admin-site-alt3',
			attributes: attributes,
			supports: supports,
			edit: function ( props ) {
				var postId = useSelect
					? useSelect( function ( select ) {
							var editor = select( 'core/editor' );
							return editor && editor.getCurrentPostId ? editor.getCurrentPostId() : 0;
					  }, [] )
					: 0;
				// 미리보기로는 서버가 아는 속성만(화이트리스트 — 다른 속성이 섞이면 REST 가 400).
				var attrs = {};
				Object.keys( serverAttributes ).forEach( function ( key ) {
					if ( SKIP.indexOf( key ) < 0 && undefined !== props.attributes[ key ] ) {
						attrs[ key ] = props.attributes[ key ];
					}
				} );
				// 사이트 편집기의 글 ID 는 문자열(템플릿) — 정수 고정 페이지 ID 일 때만 보낸다(REST post_id 는 정수).
				var query = 'number' === typeof postId && postId > 0 ? { post_id: postId } : {};
				var blockProps = useBlockProps ? useBlockProps( { className: 'kplant-ssr' } ) : { className: 'kplant-ssr' };
				var preview = el( SSR, { block: name, attributes: attrs, urlQueryArgs: query, EmptyResponsePlaceholder: Empty } );
				// 미리보기 안 링크·단추는 눌리거나 키보드로 따라가지 않게(Disabled — 없으면 pointer-events).
				return el(
					'div',
					blockProps,
					Disabled ? el( Disabled, { className: 'kplant-ssr__preview' }, preview ) : el( 'div', { className: 'kplant-ssr__preview', style: { pointerEvents: 'none' } }, preview )
				);
			},
			save: function () {
				return null;
			},
		} );
	} );
} )( window.wp, window.kplantEditorBlocks );
