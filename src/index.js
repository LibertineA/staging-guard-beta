// eslint-disable-next-line import/no-extraneous-dependencies
import {
	useState,
	useEffect,
	useRef,
	useCallback,
	render,
} from '@wordpress/element';

const MAX_UI_SAMPLES = 100;

const CATEGORY_COLORS = {
	license: { bg: '#f0f6fc', text: '#2271b1' },
	ai: { bg: '#f5efff', text: '#6b21a8' },
	webhook: { bg: '#fef3c7', text: '#92400e' },
	tracking: { bg: '#fce7f3', text: '#9d174d' },
	ecommerce: { bg: '#ecfeff', text: '#0e7490' },
};

const CHECKLIST_STATUS_STYLE = {
	pass: { bg: '#edfaef', text: '#008a20', label: 'READY' },
	warning: { bg: '#fcf9e8', text: '#996800', label: 'WARNING' },
	fail: { bg: '#fcf0f1', text: '#d63638', label: 'ACTION REQUIRED' },
};

const PRO_BADGE_STYLE = {
	display: 'inline-block',
	marginLeft: '8px',
	padding: '1px 6px',
	fontSize: '10px',
	fontWeight: 700,
	textTransform: 'uppercase',
	background: '#2271b1',
	color: '#fff',
	borderRadius: '3px',
	verticalAlign: 'middle',
};

const DEFAULT_PRIMARY_COLOR = '#2271b1';
const DEFAULT_HEADER_BG = '#ffffff';

const getContrastTextColor = ( hexColor ) => {
	if ( typeof hexColor !== 'string' ) {
		return '#1d2327';
	}
	const clean = hexColor.replace( '#', '' ).trim();
	let fullHex = clean;
	if ( clean.length === 3 ) {
		fullHex = clean
			.split( '' )
			.map( ( ch ) => ch + ch )
			.join( '' );
	}
	if ( ! /^[0-9a-fA-F]{6}$/.test( fullHex ) ) {
		return '#1d2327';
	}
	const r = parseInt( fullHex.substr( 0, 2 ), 16 );
	const g = parseInt( fullHex.substr( 2, 2 ), 16 );
	const b = parseInt( fullHex.substr( 4, 2 ), 16 );
	const yiq = ( r * 299 + g * 587 + b * 114 ) / 1000;
	return yiq >= 150 ? '#1d2327' : '#ffffff';
};

const syncWpAdminMenuBrand = ( enabled, customName ) => {
	const trimmed = typeof customName === 'string' ? customName.trim() : '';
	const resolvedName = enabled && trimmed ? trimmed : 'Staging Guard';

	const menuLabel = document.querySelector(
		'#toplevel_page_staging-guard .wp-menu-name'
	);
	if ( menuLabel ) {
		menuLabel.textContent = resolvedName;
	}

	if ( document.title && document.title.indexOf( '‹' ) !== -1 ) {
		const parts = document.title.split( '‹' );
		parts[ 0 ] = `${ resolvedName } `;
		document.title = parts.join( '‹' );
	}
};

const App = () => {
	const apiSettings =
		typeof window.sgApiSettings !== 'undefined'
			? window.sgApiSettings
			: null;
	const configApiUrl = apiSettings ? apiSettings.root + 'config' : '';
	const configExportUrl = apiSettings
		? apiSettings.root + 'config/export'
		: '';
	const configImportUrl = apiSettings
		? apiSettings.root + 'config/import'
		: '';
	const scannerApiUrl = apiSettings ? apiSettings.root + 'scanner' : '';
	const sanitizerApiUrl = apiSettings ? apiSettings.root + 'sanitizer' : '';
	const logsApiUrl = apiSettings ? apiSettings.root + 'logs' : '';
	const checklistApiUrl = apiSettings ? apiSettings.root + 'checklist' : '';
	const hubPingApiUrl = apiSettings ? apiSettings.root + 'hub/ping' : '';
	const hubStatusApiUrl = apiSettings ? apiSettings.root + 'hub/status' : '';
	const nonce = apiSettings ? apiSettings.nonce : '';

	// 1. Configuration State Management (Environment, Shield, Payments, Firewall & Hub)
	const [ config, setConfig ] = useState( {
		is_staging: false,
		environment_mode: 'auto',
		production_url: '',
		kill_switch_enabled: true,
		seo_shield: true,
		email_mode: 'log_and_discard',
		test_email: '',
		payment_sandbox: true,
		firewall: true,
		firewall_mode: 'catalog',
		block_wc_webhooks: true,
		blocked_domains: [],
		allowed_domains: [],
		disabled_rule_ids: [],
		admin_bar_badge: true,
		frontend_badge: false,
		cron_guard: true,
		hub_enabled: false,
		hub_endpoint_url: '',
		hub_secret_key: '',
		whitelabel_enabled: false,
		whitelabel_name: '',
		whitelabel_support_url: '',
		whitelabel_logo_url: '',
		whitelabel_primary_color: DEFAULT_PRIMARY_COLOR,
		whitelabel_header_bg: DEFAULT_HEADER_BG,
	} );

	const [ editionInfo, setEditionInfo ] = useState( {
		tier: 'agency',
		is_pro: true,
		is_agency: true,
		label: 'AGENCY EDITION',
	} );

	const [ declarativeRules, setDeclarativeRules ] = useState( [] );
	const [ ruleCategoryFilter, setRuleCategoryFilter ] = useState( 'all' );

	const [ envStatus, setEnvStatus ] = useState( {
		wp_env_type: 'production',
		current_url: '',
		clone_detected: false,
		production_failsafe_triggered: false,
		effective_is_staging: false,
		protection_reason: 'Loading environment status...',
	} );

	const [ isLoading, setIsLoading ] = useState( true );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ activeTab, setActiveTab ] = useState( 'shield' );
	const [ notice, setNotice ] = useState( null );

	// 2. Evidence Log State Management (Phase 2)
	const [ logData, setLogData ] = useState( {
		stats: {
			total_emails_blocked: 0,
			total_api_requests_mocked: 0,
			last_event_at: '',
		},
		entries: [],
	} );
	const [ isLoadingLogs, setIsLoadingLogs ] = useState( false );
	const [ logFilter, setLogFilter ] = useState( 'all' );
	const [ previewEmailEntry, setPreviewEmailEntry ] = useState( null );
	const [ previewMode, setPreviewMode ] = useState( 'html' );
	const [ isExportingBlueprint, setIsExportingBlueprint ] = useState( false );
	const [ isImportingBlueprint, setIsImportingBlueprint ] = useState( false );
	const blueprintFileInputRef = useRef( null );

	// 3. Pre-Flight Scanner State Management (Phase 6)
	const [ scannerInput, setScannerInput ] = useState( {
		search: '',
		replace: '',
		dry_run: true,
	} );

	const [ scanState, setScanState ] = useState( {
		isRunning: false,
		isCompleted: false,
		currentTable: '',
		tableIndex: 0,
		totalTables: 3,
		rowsScanned: 0,
		matchesFound: 0,
		rowsUpdated: 0,
		samples: [],
	} );

	const abortScanRef = useRef( false );

	// 4. Pre-Launch Checklist State Management (Phase 7)
	const [ checklistData, setChecklistData ] = useState( {
		readiness_score: 0,
		passed_count: 0,
		total_count: 7,
		all_passed: false,
		checked_at: '',
		items: [],
	} );
	const [ isLoadingChecklist, setIsLoadingChecklist ] = useState( false );
	const [ isGoingLive, setIsGoingLive ] = useState( false );

	// 5. GDPR Database Sanitizer State Management (Phase 8)
	const [ sanitizerInput, setSanitizerInput ] = useState( {
		sanitize_users: true,
		sanitize_orders: true,
		sanitize_comments: true,
		dry_run: true,
		confirm_text: '',
	} );

	const [ sanitizerState, setSanitizerState ] = useState( {
		isRunning: false,
		isCompleted: false,
		currentStep: '',
		stepIndex: 0,
		totalSteps: 5,
		rowsInspected: 0,
		piiFound: 0,
		rowsSanitized: 0,
		samples: [],
	} );

	const abortSanitizerRef = useRef( false );

	// 6. Agency Hub State Management (Phase 9)
	const [ isPingingHub, setIsPingingHub ] = useState( false );
	const [ hubPreviewResult, setHubPreviewResult ] = useState( null );

	const fetchEvidenceLogs = useCallback( () => {
		if ( ! logsApiUrl ) {
			return;
		}
		setIsLoadingLogs( true );
		fetch( logsApiUrl, {
			method: 'GET',
			headers: { 'X-WP-Nonce': nonce },
		} )
			.then( ( res ) => {
				if ( ! res.ok ) {
					throw new Error( 'Failed to load logs' );
				}
				return res.json();
			} )
			.then( ( data ) => {
				if ( data ) {
					setLogData( {
						stats: data.stats || {
							total_emails_blocked: 0,
							total_api_requests_mocked: 0,
							last_event_at: '',
						},
						entries: Array.isArray( data.entries )
							? data.entries
							: [],
					} );
				}
				setIsLoadingLogs( false );
			} )
			.catch( () => {
				setIsLoadingLogs( false );
			} );
	}, [ logsApiUrl, nonce ] );

	const fetchChecklist = useCallback( () => {
		if ( ! checklistApiUrl ) {
			return;
		}
		setIsLoadingChecklist( true );
		fetch( checklistApiUrl, {
			method: 'GET',
			headers: { 'X-WP-Nonce': nonce },
		} )
			.then( ( res ) => {
				if ( ! res.ok ) {
					throw new Error( 'Failed to load checklist' );
				}
				return res.json();
			} )
			.then( ( data ) => {
				if ( data && Array.isArray( data.items ) ) {
					setChecklistData( data );
				}
				setIsLoadingChecklist( false );
			} )
			.catch( () => {
				setIsLoadingChecklist( false );
			} );
	}, [ checklistApiUrl, nonce ] );

	// 7. Load configuration on mount (GET)
	useEffect( () => {
		if ( ! configApiUrl ) {
			setIsLoading( false );
			return;
		}

		fetch( configApiUrl, {
			method: 'GET',
			headers: { 'X-WP-Nonce': nonce },
		} )
			.then( ( res ) => {
				if ( ! res.ok ) {
					throw new Error( 'Network response was not ok' );
				}
				return res.json();
			} )
			.then( ( data ) => {
				if ( data && data.environment_status ) {
					setEnvStatus( ( prev ) => ( {
						...prev,
						...data.environment_status,
					} ) );
				}
				if ( data && data.edition_info ) {
					setEditionInfo( data.edition_info );
				}
				if ( data && Array.isArray( data.declarative_rules ) ) {
					setDeclarativeRules( data.declarative_rules );
				}
				setConfig( ( prev ) => ( { ...prev, ...data } ) );
				syncWpAdminMenuBrand(
					!! data.whitelabel_enabled,
					data.whitelabel_name
				);
				setIsLoading( false );
			} )
			.catch( () => {
				setNotice( {
					type: 'error',
					message: 'Failed to load configuration from the server.',
				} );
				setIsLoading( false );
			} );
	}, [ configApiUrl, nonce ] );

	// Refresh Evidence Log or Pre-Launch Checklist automatically when switching tabs.
	useEffect( () => {
		if ( activeTab === 'logs' ) {
			fetchEvidenceLogs();
		} else if ( activeTab === 'checklist' ) {
			fetchChecklist();
		}
	}, [ activeTab, fetchEvidenceLogs, fetchChecklist ] );

	// Edge Case Protection: Prevent White Screen of Death if localized API settings are missing.
	if ( ! apiSettings ) {
		return (
			<div
				className="notice notice-error"
				style={ { marginTop: '20px' } }
			>
				<p>
					<strong>Staging Guard Error:</strong> REST API settings
					(sgApiSettings) are missing. Please check your PHP enqueues.
				</p>
			</div>
		);
	}

	const handleOpenMediaLibrary = () => {
		if ( typeof window.wp === 'undefined' || ! window.wp.media ) {
			setNotice( {
				type: 'error',
				message:
					'WordPress Media Library is unavailable. Please paste a direct image URL instead.',
			} );
			return;
		}

		const frame = window.wp.media( {
			title: 'Select Agency Logo',
			button: { text: 'Use as Agency Logo' },
			multiple: false,
			library: { type: 'image' },
		} );

		frame.on( 'select', () => {
			const attachment = frame
				.state()
				.get( 'selection' )
				.first()
				.toJSON();
			if ( attachment && attachment.url ) {
				setConfig( ( prev ) => ( {
					...prev,
					whitelabel_logo_url: attachment.url,
				} ) );
			}
		} );

		frame.open();
	};

	const handleResetBrandColors = () => {
		setConfig( ( prev ) => ( {
			...prev,
			whitelabel_primary_color: DEFAULT_PRIMARY_COLOR,
			whitelabel_header_bg: DEFAULT_HEADER_BG,
		} ) );
	};

	const handleExportBlueprint = () => {
		if ( ! configExportUrl ) {
			return;
		}
		setIsExportingBlueprint( true );
		setNotice( null );

		fetch( configExportUrl, {
			method: 'GET',
			headers: { 'X-WP-Nonce': nonce },
		} )
			.then( ( res ) => {
				if ( ! res.ok ) {
					throw new Error( 'Export failed' );
				}
				return res.json();
			} )
			.then( ( blueprint ) => {
				const blob = new Blob(
					[ JSON.stringify( blueprint, null, 2 ) ],
					{ type: 'application/json' }
				);
				const downloadUrl = URL.createObjectURL( blob );
				const link = document.createElement( 'a' );
				const dateStr = new Date().toISOString().slice( 0, 10 );
				link.href = downloadUrl;
				link.download = `staging-guard-blueprint-${ dateStr }.json`;
				document.body.appendChild( link );
				link.click();
				document.body.removeChild( link );
				URL.revokeObjectURL( downloadUrl );
				setNotice( {
					type: 'success',
					message: 'Configuration blueprint exported successfully.',
				} );
				setIsExportingBlueprint( false );
			} )
			.catch( () => {
				setNotice( {
					type: 'error',
					message: 'Failed to export configuration blueprint.',
				} );
				setIsExportingBlueprint( false );
			} );
	};

	const handleImportBlueprintFile = ( event ) => {
		const file =
			event.target.files && event.target.files[ 0 ]
				? event.target.files[ 0 ]
				: null;
		if ( ! file || ! configImportUrl ) {
			return;
		}

		setIsImportingBlueprint( true );
		setNotice( null );

		const reader = new window.FileReader();
		reader.onload = ( loadEvent ) => {
			try {
				const parsed = JSON.parse(
					String( loadEvent.target.result || '{}' )
				);
				fetch( configImportUrl, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( parsed ),
				} )
					.then( ( res ) => {
						if ( ! res.ok ) {
							throw new Error( 'Import failed' );
						}
						return res.json();
					} )
					.then( ( data ) => {
						if ( data && data.config ) {
							setConfig( ( prev ) => ( {
								...prev,
								...data.config,
							} ) );
							syncWpAdminMenuBrand(
								!! data.config.whitelabel_enabled,
								data.config.whitelabel_name
							);
						}
						if ( data && data.environment_status ) {
							setEnvStatus( ( prev ) => ( {
								...prev,
								...data.environment_status,
							} ) );
						}
						if ( data && data.edition_info ) {
							setEditionInfo( data.edition_info );
						}
						if ( data && Array.isArray( data.declarative_rules ) ) {
							setDeclarativeRules( data.declarative_rules );
						}
						setNotice( {
							type: 'success',
							message:
								data.message ||
								'Configuration blueprint imported successfully.',
						} );
						setIsImportingBlueprint( false );
					} )
					.catch( () => {
						setNotice( {
							type: 'error',
							message:
								'Failed to import configuration blueprint.',
						} );
						setIsImportingBlueprint( false );
					} );
			} catch {
				setNotice( {
					type: 'error',
					message: 'Invalid JSON file selected.',
				} );
				setIsImportingBlueprint( false );
			}
		};
		reader.readAsText( file );
		event.target.value = '';
	};

	// 8. Save configuration to server (POST)
	const handleSave = () => {
		setIsSaving( true );
		setNotice( null );

		fetch( configApiUrl, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce,
			},
			body: JSON.stringify( config ),
		} )
			.then( ( res ) => {
				if ( ! res.ok ) {
					throw new Error( 'Save failed' );
				}
				return res.json();
			} )
			.then( ( data ) => {
				if ( data && data.environment_status ) {
					setEnvStatus( ( prev ) => ( {
						...prev,
						...data.environment_status,
					} ) );
				}
				if ( data && data.edition_info ) {
					setEditionInfo( data.edition_info );
				}
				if ( data && Array.isArray( data.declarative_rules ) ) {
					setDeclarativeRules( data.declarative_rules );
				}
				syncWpAdminMenuBrand(
					!! config.whitelabel_enabled,
					config.whitelabel_name
				);
				setNotice( {
					type: 'success',
					message: 'Configuration saved successfully!',
				} );
				setIsSaving( false );
			} )
			.catch( () => {
				setNotice( {
					type: 'error',
					message: 'Failed to save configuration. Please try again.',
				} );
				setIsSaving( false );
			} );
	};

	const handleToggleDeclarativeRule = ( ruleId, isEnabled ) => {
		const currentDisabled = Array.isArray( config.disabled_rule_ids )
			? config.disabled_rule_ids
			: [];

		const updatedDisabled = isEnabled
			? currentDisabled.filter( ( id ) => id !== ruleId )
			: [ ...new Set( [ ...currentDisabled, ruleId ] ) ];

		updateConfig( 'disabled_rule_ids', updatedDisabled );
		setDeclarativeRules( ( prev ) =>
			prev.map( ( rule ) =>
				rule.id === ruleId ? { ...rule, enabled: isEnabled } : rule
			)
		);
	};

	const handleClearLogs = () => {
		setIsLoadingLogs( true );
		fetch( logsApiUrl + '/clear', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce,
			},
		} )
			.then( ( res ) => {
				if ( ! res.ok ) {
					throw new Error( 'Clear failed' );
				}
				return res.json();
			} )
			.then( ( payload ) => {
				if ( payload && payload.data ) {
					setLogData( payload.data );
				}
				setNotice( {
					type: 'success',
					message: 'Evidence log cleared successfully.',
				} );
				setIsLoadingLogs( false );
			} )
			.catch( () => {
				setNotice( {
					type: 'error',
					message: 'Failed to clear evidence log.',
				} );
				setIsLoadingLogs( false );
			} );
	};

	const handleExecuteGoLive = () => {
		// eslint-disable-next-line no-alert
		const confirmed = window.confirm(
			'Switch site to Production Mode for Launch?\n\nThis will:\n- Switch Staging Guard to Production Mode\n- Disable X-Robots-Tag noindex headers\n- Enable WordPress search engine indexing (blog_public = 1)\n- Disable Email Quarantine, Payment Sandbox, and API Firewall mocks'
		);
		if ( ! confirmed ) {
			return;
		}

		setIsGoingLive( true );
		setNotice( null );

		fetch( checklistApiUrl + '/go-live', {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce,
			},
		} )
			.then( ( res ) => {
				if ( ! res.ok ) {
					throw new Error( 'Go-Live switch failed' );
				}
				return res.json();
			} )
			.then( ( payload ) => {
				if ( payload && payload.config ) {
					setConfig( ( prev ) => ( { ...prev, ...payload.config } ) );
					if ( payload.config.environment_status ) {
						setEnvStatus( payload.config.environment_status );
					}
				}
				if ( payload && payload.checklist ) {
					setChecklistData( payload.checklist );
				}
				setNotice( {
					type: 'success',
					message:
						payload.message ||
						'Site switched to Production Mode for launch!',
				} );
				setIsGoingLive( false );
			} )
			.catch( () => {
				setNotice( {
					type: 'error',
					message: 'Failed to execute Go-Live transition.',
				} );
				setIsGoingLive( false );
			} );
	};

	const handleGenerateHubSecret = () => {
		const chars =
			'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		let generated = 'sghub_';
		for ( let i = 0; i < 32; i++ ) {
			generated += chars.charAt(
				Math.floor( Math.random() * chars.length )
			);
		}
		updateConfig( 'hub_secret_key', generated );
	};

	const handleTestHubPing = () => {
		setIsPingingHub( true );
		setNotice( null );

		fetch( hubPingApiUrl, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce,
			},
			body: JSON.stringify( {
				hub_endpoint_url: config.hub_endpoint_url,
				hub_secret_key: config.hub_secret_key,
			} ),
		} )
			.then( ( res ) => {
				if ( ! res.ok ) {
					throw new Error( 'Hub ping request failed' );
				}
				return res.json();
			} )
			.then( ( data ) => {
				setHubPreviewResult( data );
				setNotice( {
					type: 'success',
					message:
						data.status_label ||
						'Heartbeat telemetry packet generated!',
				} );
				setIsPingingHub( false );
			} )
			.catch( () => {
				setNotice( {
					type: 'error',
					message: 'Failed to generate or dispatch Hub Heartbeat.',
				} );
				setIsPingingHub( false );
			} );
	};

	const updateConfig = ( key, value ) => {
		setConfig( ( prev ) => ( { ...prev, [ key ]: value } ) );
	};

	const updateScannerInput = ( key, value ) => {
		setScannerInput( ( prev ) => ( { ...prev, [ key ]: value } ) );
	};

	const updateSanitizerInput = ( key, value ) => {
		setSanitizerInput( ( prev ) => ( { ...prev, [ key ]: value } ) );
	};

	// 9. Pre-Flight Scanner Batch Engine (Phase 6)
	const handleStartScan = async () => {
		const searchVal = scannerInput.search.trim();

		if ( searchVal.length < 3 ) {
			setNotice( {
				type: 'error',
				message: 'Search string must be at least 3 characters long.',
			} );
			return;
		}

		const replaceVal = scannerInput.replace.trim();
		const isDryRun = scannerInput.dry_run;

		if ( ! isDryRun ) {
			if ( ! replaceVal ) {
				setNotice( {
					type: 'error',
					message:
						'Replacement string is required when executing a Live Replace.',
				} );
				return;
			}
			if ( searchVal === replaceVal ) {
				setNotice( {
					type: 'error',
					message:
						'Search and Replacement strings cannot be identical.',
				} );
				return;
			}

			// Edge Case 1: Explicit confirmation gate before mutating database records.
			// eslint-disable-next-line no-alert
			const confirmed = window.confirm(
				`WARNING: You are about to permanently replace "${ searchVal }" with "${ replaceVal }" across the database (wp_options, wp_posts, wp_postmeta).\n\nHave you created a database backup and verified the Dry Run results?`
			);
			if ( ! confirmed ) {
				return;
			}
		}

		setNotice( null );
		abortScanRef.current = false;

		setScanState( {
			isRunning: true,
			isCompleted: false,
			currentTable: 'options',
			tableIndex: 0,
			totalTables: 3,
			rowsScanned: 0,
			matchesFound: 0,
			rowsUpdated: 0,
			samples: [],
		} );

		let tableIndex = 0;
		let lastId = 0;
		let isDone = false;

		try {
			while ( ! isDone && ! abortScanRef.current ) {
				const response = await fetch( scannerApiUrl, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( {
						search: searchVal,
						replace: replaceVal,
						dry_run: isDryRun,
						table_index: tableIndex,
						last_id: lastId,
						batch_size: 500,
					} ),
				} );

				const payload = await response.json();

				if ( ! response.ok ) {
					throw new Error(
						payload.message || 'Database scanner request failed.'
					);
				}

				const batchStats = payload.stats || {};
				const batchSamples = Array.isArray( batchStats.sample_matches )
					? batchStats.sample_matches
					: [];

				setScanState( ( prev ) => {
					const mergedSamples =
						prev.samples.length < MAX_UI_SAMPLES
							? [ ...prev.samples, ...batchSamples ].slice(
									0,
									MAX_UI_SAMPLES
								)
							: prev.samples;

					return {
						...prev,
						currentTable:
							payload.current_table || prev.currentTable,
						tableIndex:
							typeof payload.next_table_index === 'number'
								? payload.next_table_index
								: prev.tableIndex,
						totalTables: payload.total_tables || prev.totalTables,
						rowsScanned:
							prev.rowsScanned + ( batchStats.rows_scanned || 0 ),
						matchesFound:
							prev.matchesFound +
							( batchStats.matches_found || 0 ),
						rowsUpdated:
							prev.rowsUpdated + ( batchStats.rows_updated || 0 ),
						samples: mergedSamples,
					};
				} );

				isDone = !! payload.done;
				tableIndex = payload.next_table_index;
				lastId = payload.next_last_id;
			}

			if ( abortScanRef.current ) {
				setScanState( ( prev ) => ( { ...prev, isRunning: false } ) );
				setNotice( {
					type: 'warning',
					message: 'Database scan was stopped by the user.',
				} );
			} else {
				setScanState( ( prev ) => ( {
					...prev,
					isRunning: false,
					isCompleted: true,
				} ) );
				setNotice( {
					type: 'success',
					message: isDryRun
						? 'Pre-Flight Dry Run completed! Review the audit summary below.'
						: 'Live Database Replacement completed successfully! Object cache has been flushed.',
				} );
			}
		} catch ( error ) {
			setScanState( ( prev ) => ( { ...prev, isRunning: false } ) );
			setNotice( {
				type: 'error',
				message:
					error.message ||
					'An unexpected error occurred during database scanning.',
			} );
		}
	};

	const handleStopScan = () => {
		abortScanRef.current = true;
	};

	// 10. GDPR Database Privacy Sanitizer Batch Engine (Phase 8)
	const handleStartSanitizer = async () => {
		if (
			! sanitizerInput.sanitize_users &&
			! sanitizerInput.sanitize_orders &&
			! sanitizerInput.sanitize_comments
		) {
			setNotice( {
				type: 'error',
				message: 'Select at least one data scope to sanitize.',
			} );
			return;
		}

		const isDryRun = sanitizerInput.dry_run;

		if ( ! isDryRun ) {
			if ( ! envStatus.effective_is_staging ) {
				setNotice( {
					type: 'error',
					message:
						'Safety Lockout: Live GDPR Sanitization is only permitted when Environment Protection is ACTIVE.',
				} );
				return;
			}

			if ( sanitizerInput.confirm_text.trim() !== 'SANITIZE' ) {
				setNotice( {
					type: 'error',
					message:
						'Type SANITIZE in the confirmation box to unlock irreversible PII anonymization.',
				} );
				return;
			}
		}

		setNotice( null );
		abortSanitizerRef.current = false;

		setSanitizerState( {
			isRunning: true,
			isCompleted: false,
			currentStep: 'users',
			stepIndex: 0,
			totalSteps: 5,
			rowsInspected: 0,
			piiFound: 0,
			rowsSanitized: 0,
			samples: [],
		} );

		let stepIndex = 0;
		let lastId = 0;
		let isDone = false;

		try {
			while ( ! isDone && ! abortSanitizerRef.current ) {
				const response = await fetch( sanitizerApiUrl, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': nonce,
					},
					body: JSON.stringify( {
						dry_run: isDryRun,
						step_index: stepIndex,
						last_id: lastId,
						batch_size: 200,
						sanitize_users: sanitizerInput.sanitize_users,
						sanitize_orders: sanitizerInput.sanitize_orders,
						sanitize_comments: sanitizerInput.sanitize_comments,
					} ),
				} );

				const payload = await response.json();

				if ( ! response.ok ) {
					throw new Error(
						payload.message || 'GDPR sanitizer request failed.'
					);
				}

				const batchStats = payload.stats || {};
				const batchSamples = Array.isArray( batchStats.samples )
					? batchStats.samples
					: [];

				setSanitizerState( ( prev ) => {
					const mergedSamples =
						prev.samples.length < MAX_UI_SAMPLES
							? [ ...prev.samples, ...batchSamples ].slice(
									0,
									MAX_UI_SAMPLES
								)
							: prev.samples;

					return {
						...prev,
						currentStep: payload.current_step || prev.currentStep,
						stepIndex:
							typeof payload.next_step_index === 'number'
								? payload.next_step_index
								: prev.stepIndex,
						totalSteps: payload.total_steps || prev.totalSteps,
						rowsInspected:
							prev.rowsInspected +
							( batchStats.rows_inspected || 0 ),
						piiFound: prev.piiFound + ( batchStats.pii_found || 0 ),
						rowsSanitized:
							prev.rowsSanitized +
							( batchStats.rows_sanitized || 0 ),
						samples: mergedSamples,
					};
				} );

				isDone = !! payload.done;
				stepIndex = payload.next_step_index;
				lastId = payload.next_last_id;
			}

			if ( abortSanitizerRef.current ) {
				setSanitizerState( ( prev ) => ( {
					...prev,
					isRunning: false,
				} ) );
				setNotice( {
					type: 'warning',
					message: 'GDPR Sanitizer was stopped by the user.',
				} );
			} else {
				setSanitizerState( ( prev ) => ( {
					...prev,
					isRunning: false,
					isCompleted: true,
				} ) );
				setNotice( {
					type: 'success',
					message: isDryRun
						? 'GDPR Privacy Audit (Dry Run) completed! Review the affected PII records below.'
						: 'Live GDPR Database Sanitization completed! Customer PII has been irreversibly masked.',
				} );
			}
		} catch ( error ) {
			setSanitizerState( ( prev ) => ( { ...prev, isRunning: false } ) );
			setNotice( {
				type: 'error',
				message:
					error.message ||
					'An unexpected error occurred during GDPR sanitization.',
			} );
		}
	};

	const handleStopSanitizer = () => {
		abortSanitizerRef.current = true;
	};

	if ( isLoading ) {
		return (
			<div style={ { padding: '20px' } }>
				Loading Staging Guard Engine...
			</div>
		);
	}

	const progressPercent = scanState.isCompleted
		? 100
		: Math.min(
				95,
				Math.round(
					( scanState.tableIndex / ( scanState.totalTables || 3 ) ) *
						100
				)
			);

	const sanitizerProgressPercent = sanitizerState.isCompleted
		? 100
		: Math.min(
				95,
				Math.round(
					( sanitizerState.stepIndex /
						( sanitizerState.totalSteps || 3 ) ) *
						100
				)
			);

	let scanButtonText = 'Execute Live Database Replace';
	if ( scanState.isRunning ) {
		scanButtonText = 'Processing Database Batches...';
	} else if ( scannerInput.dry_run ) {
		scanButtonText = 'Run Pre-Flight Audit (Dry Run)';
	}

	let sanitizerButtonText = 'Execute Irreversible GDPR Sanitization';
	if ( sanitizerState.isRunning ) {
		sanitizerButtonText = 'Anonymizing Records...';
	} else if ( sanitizerInput.dry_run ) {
		sanitizerButtonText = 'Run GDPR PII Audit (Dry Run)';
	}

	const filteredEntries = logData.entries.filter( ( entry ) => {
		if ( logFilter === 'all' ) {
			return true;
		}
		return entry.type === logFilter;
	} );

	const filteredRules = declarativeRules.filter( ( rule ) => {
		if ( ruleCategoryFilter === 'all' ) {
			return true;
		}
		return rule.category === ruleCategoryFilter;
	} );

	const isWhiteLabeled = !! config.whitelabel_enabled;
	const customBrandTitle =
		isWhiteLabeled && config.whitelabel_name
			? `${ config.whitelabel_name } Control Panel`
			: 'Staging Guard Control Panel';
	const brandPrimaryColor =
		isWhiteLabeled && config.whitelabel_primary_color
			? config.whitelabel_primary_color
			: DEFAULT_PRIMARY_COLOR;
	const brandHeaderBg =
		isWhiteLabeled && config.whitelabel_header_bg
			? config.whitelabel_header_bg
			: DEFAULT_HEADER_BG;
	const brandHeaderText = getContrastTextColor( brandHeaderBg );
	const brandPrimaryText = getContrastTextColor( brandPrimaryColor );
	const getNavTabStyle = ( tabKey ) => {
		if ( ! isWhiteLabeled || activeTab !== tabKey ) {
			return undefined;
		}
		return {
			borderTop: `3px solid ${ brandPrimaryColor }`,
			color: '#1d2327',
			fontWeight: 600,
		};
	};

	return (
		<div className="wrap">
			<div
				style={
					isWhiteLabeled
						? {
								display: 'flex',
								alignItems: 'center',
								justifyContent: 'space-between',
								flexWrap: 'wrap',
								gap: '12px',
								background: brandHeaderBg,
								color: brandHeaderText,
								padding: '14px 18px',
								borderRadius: '4px',
								border: '1px solid #ccd0d4',
								borderLeft: `4px solid ${ brandPrimaryColor }`,
								marginTop: '10px',
							}
						: {
								display: 'flex',
								alignItems: 'center',
								justifyContent: 'space-between',
								flexWrap: 'wrap',
								gap: '12px',
							}
				}
			>
				<div
					style={ {
						display: 'flex',
						alignItems: 'center',
						gap: '12px',
					} }
				>
					{ isWhiteLabeled && config.whitelabel_logo_url && (
						<img
							src={ config.whitelabel_logo_url }
							alt={ customBrandTitle }
							style={ {
								maxHeight: '40px',
								maxWidth: '180px',
								width: 'auto',
								objectFit: 'contain',
								display: 'block',
							} }
						/>
					) }
					<h1
						className="wp-heading-inline"
						style={
							isWhiteLabeled
								? {
										color: brandHeaderText,
										margin: 0,
										padding: 0,
									}
								: undefined
						}
					>
						{ customBrandTitle }
					</h1>
					{ ! isWhiteLabeled && (
						<span
							style={ {
								padding: '3px 10px',
								borderRadius: '12px',
								fontSize: '11px',
								fontWeight: 700,
								background: editionInfo.is_pro
									? '#00a32a'
									: '#646970',
								color: '#fff',
							} }
						>
							{ editionInfo.label }
						</span>
					) }
				</div>
				{ isWhiteLabeled && config.whitelabel_support_url && (
					<a
						href={ config.whitelabel_support_url }
						target="_blank"
						rel="noreferrer"
						className="button"
						style={ {
							background: brandPrimaryColor,
							borderColor: brandPrimaryColor,
							color: brandPrimaryText,
						} }
					>
						Agency Support Portal &rarr;
					</a>
				) }
			</div>
			<hr className="wp-header-end" />

			{ /* Notification Banner */ }
			{ notice && (
				<div
					className={ `notice notice-${ notice.type } is-dismissible` }
					style={ { marginTop: '15px' } }
				>
					<p>{ notice.message }</p>
				</div>
			) }

			{ /* Tab Navigation */ }
			<h2 className="nav-tab-wrapper" style={ { marginTop: '20px' } }>
				<button
					type="button"
					className={ `nav-tab ${
						activeTab === 'shield' ? 'nav-tab-active' : ''
					}` }
					style={ getNavTabStyle( 'shield' ) }
					onClick={ () => setActiveTab( 'shield' ) }
				>
					Shield Settings
				</button>
				<button
					type="button"
					className={ `nav-tab ${
						activeTab === 'firewall' ? 'nav-tab-active' : ''
					}` }
					style={ getNavTabStyle( 'firewall' ) }
					onClick={ () => setActiveTab( 'firewall' ) }
				>
					API Firewall
				</button>
				<button
					type="button"
					className={ `nav-tab ${
						activeTab === 'logs' ? 'nav-tab-active' : ''
					}` }
					style={ getNavTabStyle( 'logs' ) }
					onClick={ () => setActiveTab( 'logs' ) }
				>
					Evidence Log
				</button>
				<button
					type="button"
					className={ `nav-tab ${
						activeTab === 'scanner' ? 'nav-tab-active' : ''
					}` }
					style={ getNavTabStyle( 'scanner' ) }
					onClick={ () => setActiveTab( 'scanner' ) }
				>
					Pre-Flight Scanner
					{ ! editionInfo.is_pro && (
						<span style={ PRO_BADGE_STYLE }>PRO</span>
					) }
				</button>
				<button
					type="button"
					className={ `nav-tab ${
						activeTab === 'checklist' ? 'nav-tab-active' : ''
					}` }
					style={ getNavTabStyle( 'checklist' ) }
					onClick={ () => setActiveTab( 'checklist' ) }
				>
					Pre-Launch Checklist
				</button>
				<button
					type="button"
					className={ `nav-tab ${
						activeTab === 'sanitizer' ? 'nav-tab-active' : ''
					}` }
					style={ getNavTabStyle( 'sanitizer' ) }
					onClick={ () => setActiveTab( 'sanitizer' ) }
				>
					GDPR Sanitizer
					{ ! editionInfo.is_pro && (
						<span style={ PRO_BADGE_STYLE }>PRO</span>
					) }
				</button>
				<button
					type="button"
					className={ `nav-tab ${
						activeTab === 'hub' ? 'nav-tab-active' : ''
					}` }
					style={ getNavTabStyle( 'hub' ) }
					onClick={ () => setActiveTab( 'hub' ) }
				>
					Agency Hub
					{ ! editionInfo.is_pro && (
						<span style={ PRO_BADGE_STYLE }>AGENCY</span>
					) }
				</button>
			</h2>

			{ /* Main Content Area */ }
			<div
				style={ {
					background: '#fff',
					padding: '20px',
					border: '1px solid #ccd0d4',
					borderTop: 'none',
				} }
			>
				{ /* --- SHIELD TAB --- */ }
				{ activeTab === 'shield' && (
					<div>
						{ /* Phase 1: Environment Identity & Kill-Switch Status Card */ }
						<div
							style={ {
								marginBottom: '20px',
								padding: '14px 18px',
								background: envStatus.effective_is_staging
									? '#f0f6fc'
									: '#fcf9e8',
								borderLeft: `4px solid ${
									envStatus.effective_is_staging
										? '#2271b1'
										: '#dba617'
								}`,
								borderRadius: '2px',
							} }
						>
							<div
								style={ {
									display: 'flex',
									justifyContent: 'space-between',
									alignItems: 'center',
									flexWrap: 'wrap',
									gap: '10px',
								} }
							>
								<div>
									<strong>Environment Protection: </strong>
									<span
										style={ {
											color: envStatus.effective_is_staging
												? '#00a32a'
												: '#d63638',
											fontWeight: 700,
										} }
									>
										{ envStatus.effective_is_staging
											? 'ACTIVE (PROTECTED)'
											: 'INACTIVE (LIVE / BYPASSED)' }
									</span>
									<span
										style={ {
											marginLeft: '10px',
											color: '#50575e',
										} }
									>
										— { envStatus.protection_reason }
									</span>
								</div>
								<div style={ { fontSize: '12px' } }>
									<code>
										WP_ENVIRONMENT_TYPE:{ ' ' }
										{ envStatus.wp_env_type }
									</code>
									{ envStatus.current_url && (
										<code style={ { marginLeft: '8px' } }>
											URL: { envStatus.current_url }
										</code>
									) }
								</div>
							</div>
						</div>

						<table className="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row">
										<label htmlFor="sg-environment-mode">
											Environment Detection Mode
										</label>
									</th>
									<td>
										<select
											id="sg-environment-mode"
											value={
												config.environment_mode ||
												'auto'
											}
											onChange={ ( e ) =>
												updateConfig(
													'environment_mode',
													e.target.value
												)
											}
										>
											<option value="auto">
												Auto-Detect (WP_ENVIRONMENT_TYPE
												+ Clone Kill-Switch)
											</option>
											<option value="staging">
												Force Staging Mode (Always
												Protect)
											</option>
											<option value="production">
												Force Production Mode (Bypass
												All Unless Cloned)
											</option>
										</select>
										<p className="description">
											In Auto mode, protections activate
											automatically if{ ' ' }
											<code>WP_ENVIRONMENT_TYPE</code> is
											staging/development/local, if the
											Clone Kill-Switch trips, or if the
											toggle below is enabled.
										</p>
									</td>
								</tr>
								<tr>
									<th scope="row">Enable Staging Mode</th>
									<td>
										<label htmlFor="sg-is-staging">
											<input
												id="sg-is-staging"
												type="checkbox"
												checked={ !! config.is_staging }
												onChange={ ( e ) =>
													updateConfig(
														'is_staging',
														e.target.checked
													)
												}
											/>
											Activate the core Staging Guard
											engine when in Auto mode.
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">
										Domain Clone Kill-Switch
									</th>
									<td>
										<label htmlFor="sg-kill-switch">
											<input
												id="sg-kill-switch"
												type="checkbox"
												checked={
													config.kill_switch_enabled !==
													false
												}
												onChange={ ( e ) =>
													updateConfig(
														'kill_switch_enabled',
														e.target.checked
													)
												}
											/>
											Automatically lock down the site if
											cloned to a new domain/URL, and
											auto-bypass protections when running
											on the Production URL.
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-production-url">
											Production Site URL
										</label>
									</th>
									<td>
										<input
											id="sg-production-url"
											type="url"
											className="regular-text code"
											value={
												config.production_url || ''
											}
											onChange={ ( e ) =>
												updateConfig(
													'production_url',
													e.target.value
												)
											}
											placeholder="https://client-live-site.com"
										/>
										<p className="description">
											Optional fail-safe: If the site is
											migrated to this Production URL,
											Staging Guard will automatically
											disable <code>noindex</code> and
											email blocking in Auto mode.
										</p>
									</td>
								</tr>
								<tr>
									<th scope="row">SEO Shield</th>
									<td>
										<label htmlFor="sg-seo-shield">
											<input
												id="sg-seo-shield"
												type="checkbox"
												checked={ !! config.seo_shield }
												onChange={ ( e ) =>
													updateConfig(
														'seo_shield',
														e.target.checked
													)
												}
											/>
											Force{ ' ' }
											<code>
												X-Robots-Tag: noindex, nofollow
											</code>{ ' ' }
											headers globally.
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-email-mode">
											Email Quarantine Mode
										</label>
									</th>
									<td>
										<select
											id="sg-email-mode"
											value={
												config.email_mode || 'none'
											}
											onChange={ ( e ) =>
												updateConfig(
													'email_mode',
													e.target.value
												)
											}
										>
											<option value="none">
												Disabled (Send normally)
											</option>
											<option value="discard">
												Silent Discard (Block all)
											</option>
											<option value="log_and_discard">
												Log &amp; Discard
											</option>
											<option value="redirect">
												Redirect to Test Email
											</option>
										</select>
									</td>
								</tr>
								{ config.email_mode === 'redirect' && (
									<tr>
										<th scope="row">
											<label htmlFor="sg-test-email">
												Test Email Address
											</label>
										</th>
										<td>
											<input
												id="sg-test-email"
												type="email"
												className="regular-text"
												value={
													config.test_email || ''
												}
												onChange={ ( e ) =>
													updateConfig(
														'test_email',
														e.target.value
													)
												}
												placeholder="dev@agency.com"
											/>
											<p className="description">
												All outgoing system emails will
												be redirected here.
											</p>
										</td>
									</tr>
								) }
								<tr>
									<th scope="row">
										Payment Gateway Sandbox
										{ ! editionInfo.is_pro && (
											<span style={ PRO_BADGE_STYLE }>
												PRO
											</span>
										) }
									</th>
									<td>
										<label htmlFor="sg-payment-sandbox">
											<input
												id="sg-payment-sandbox"
												type="checkbox"
												disabled={
													! editionInfo.is_pro
												}
												checked={
													editionInfo.is_pro &&
													config.payment_sandbox !==
														false
												}
												onChange={ ( e ) =>
													updateConfig(
														'payment_sandbox',
														e.target.checked
													)
												}
											/>
											Force WooCommerce Stripe, PayPal,
											Barion, SimplePay, Mollie, and
											WooCommerce Subscriptions into
											Sandbox / Duplicate-Site mode in
											memory (prevents real customer card
											charges).
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">
										Cron &amp; Action Scheduler Guard
									</th>
									<td>
										<label htmlFor="sg-cron-guard">
											<input
												id="sg-cron-guard"
												type="checkbox"
												checked={
													config.cron_guard !== false
												}
												onChange={ ( e ) =>
													updateConfig(
														'cron_guard',
														e.target.checked
													)
												}
											/>
											Pause WooCommerce Action Scheduler
											background queues, suppress loopback{ ' ' }
											<code>wp-cron.php</code> spawns, and
											block external OS cron bursts while
											staging protection is active.
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">Admin Bar Staging Badge</th>
									<td>
										<label htmlFor="sg-admin-bar-badge">
											<input
												id="sg-admin-bar-badge"
												type="checkbox"
												checked={
													config.admin_bar_badge !==
													false
												}
												onChange={ ( e ) =>
													updateConfig(
														'admin_bar_badge',
														e.target.checked
													)
												}
											/>
											Display a color-coded status badge
											with live blocked counts in the
											WordPress Admin Bar (uses your
											White-Label brand when active).
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">
										Frontend Staging Indicator
									</th>
									<td>
										<label htmlFor="sg-frontend-badge">
											<input
												id="sg-frontend-badge"
												type="checkbox"
												checked={
													!! config.frontend_badge
												}
												onChange={ ( e ) =>
													updateConfig(
														'frontend_badge',
														e.target.checked
													)
												}
											/>
											Show a compact, dismissible
											bottom-right staging pill on
											frontend pages for client previews.
										</label>
									</td>
								</tr>
							</tbody>
						</table>

						<hr style={ { margin: '20px 0' } } />

						<div
							style={ {
								background: '#f6f7f7',
								border: '1px solid #dcdcde',
								borderRadius: '4px',
								padding: '16px 18px',
							} }
						>
							<div
								style={ {
									display: 'flex',
									justifyContent: 'space-between',
									alignItems: 'center',
									flexWrap: 'wrap',
									gap: '12px',
								} }
							>
								<div>
									<h3 style={ { margin: '0 0 4px 0' } }>
										Agency Configuration Blueprints &amp;
										WP-CLI
									</h3>
									<p
										className="description"
										style={ { margin: 0 } }
									>
										Export Shield, Firewall, Email, Cron,
										and White-Label settings as a portable
										JSON blueprint (site URLs and Hub
										secrets are excluded automatically).
									</p>
								</div>
								<div
									style={ {
										display: 'flex',
										gap: '8px',
										alignItems: 'center',
									} }
								>
									<button
										type="button"
										className="button"
										disabled={ isExportingBlueprint }
										onClick={ handleExportBlueprint }
									>
										{ isExportingBlueprint
											? 'Exporting...'
											: 'Export Blueprint (JSON)' }
									</button>
									<input
										ref={ blueprintFileInputRef }
										type="file"
										accept=".json,application/json"
										style={ { display: 'none' } }
										onChange={ handleImportBlueprintFile }
									/>
									<button
										type="button"
										className="button button-secondary"
										disabled={ isImportingBlueprint }
										onClick={ () =>
											blueprintFileInputRef.current &&
											blueprintFileInputRef.current.click()
										}
									>
										{ isImportingBlueprint
											? 'Importing...'
											: 'Import Blueprint (JSON)' }
									</button>
								</div>
							</div>
							<p
								className="description"
								style={ { marginTop: '10px', marginBottom: 0 } }
							>
								WP-CLI automation:{ ' ' }
								<code>wp staging-guard status</code>,{ ' ' }
								<code>wp staging-guard export</code>,{ ' ' }
								<code>
									wp staging-guard import &lt;file&gt;
								</code>
								, <code>wp staging-guard sanitize --yes</code>,{ ' ' }
								<code>wp staging-guard go-live --yes</code>.
							</p>
						</div>
					</div>
				) }

				{ /* --- FIREWALL TAB (Phase 3 & 4 Extended Declarative Firewall) --- */ }
				{ activeTab === 'firewall' && (
					<div>
						<table className="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row">Dynamic API Firewall</th>
									<td>
										<label htmlFor="sg-firewall-enabled">
											<input
												id="sg-firewall-enabled"
												type="checkbox"
												checked={ !! config.firewall }
												onChange={ ( e ) =>
													updateConfig(
														'firewall',
														e.target.checked
													)
												}
											/>
											Enable the Declarative API Firewall
											engine to intercept and mock
											outbound requests (Licenses, AI
											APIs, Webhooks, Tracking).
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-firewall-mode">
											Firewall Filtering Mode
										</label>
									</th>
									<td>
										<select
											id="sg-firewall-mode"
											value={
												config.firewall_mode ||
												'catalog'
											}
											onChange={ ( e ) =>
												updateConfig(
													'firewall_mode',
													e.target.value
												)
											}
										>
											<option value="catalog">
												Declarative Catalog + Custom
												Blocklist (Default)
											</option>
											<option value="strict">
												Strict Whitelist Mode (Block ALL
												External Domains Except WP.org
												&amp; Whitelist)
											</option>
										</select>
										<p className="description">
											In{ ' ' }
											<strong>
												Strict Whitelist Mode
											</strong>
											, every outbound HTTP request
											(except <code>wordpress.org</code>,
											your site&apos;s own host loopbacks,
											and Allowed Domains below) is
											intercepted and mocked with 200 OK
											JSON.
										</p>
									</td>
								</tr>
								{ config.firewall_mode === 'strict' && (
									<tr>
										<th scope="row">
											<label htmlFor="sg-allowed-domains">
												Allowed Whitelist Domains
											</label>
										</th>
										<td>
											<textarea
												id="sg-allowed-domains"
												className="large-text code"
												rows="4"
												value={
													Array.isArray(
														config.allowed_domains
													)
														? config.allowed_domains.join(
																'\n'
															)
														: ''
												}
												onChange={ ( e ) => {
													const domains =
														e.target.value
															.split( '\n' )
															.map( ( d ) =>
																d.trim()
															)
															.filter(
																( d ) => d
															);
													updateConfig(
														'allowed_domains',
														domains
													);
												} }
												placeholder="cdn.example.com&#10;api.trusted-dev-tool.com"
											/>
											<p className="description">
												Add one domain per line to allow
												through even when Strict
												Whitelist Mode is active (
												<code>wordpress.org</code> is
												always permitted).
											</p>
										</td>
									</tr>
								) }
								<tr>
									<th scope="row">
										WooCommerce Webhook Shield
										{ ! editionInfo.is_pro && (
											<span style={ PRO_BADGE_STYLE }>
												PRO
											</span>
										) }
									</th>
									<td>
										<label htmlFor="sg-block-wc-webhooks">
											<input
												id="sg-block-wc-webhooks"
												type="checkbox"
												disabled={
													! editionInfo.is_pro
												}
												checked={
													editionInfo.is_pro &&
													config.block_wc_webhooks !==
														false
												}
												onChange={ ( e ) =>
													updateConfig(
														'block_wc_webhooks',
														e.target.checked
													)
												}
											/>
											Block all outgoing WooCommerce
											Webhooks (
											<code>
												woocommerce_webhook_should_deliver
											</code>
											) and record them in the Evidence
											Log.
										</label>
									</td>
								</tr>
							</tbody>
						</table>

						<div
							style={ {
								display: 'flex',
								justifyContent: 'space-between',
								alignItems: 'center',
								flexWrap: 'wrap',
								gap: '10px',
								marginTop: '10px',
								marginBottom: '10px',
							} }
						>
							<div>
								<h3 style={ { margin: '0 0 4px 0' } }>
									Declarative Firewall Rules Catalog
									(rules.json v1.2.0)
								</h3>
								<p
									className="description"
									style={ { margin: 0 } }
								>
									Toggle individual vendor rules below and
									click <strong>Save Configuration</strong> to
									update the active <code>rules.json</code>{ ' ' }
									schema.
								</p>
							</div>
							<div>
								<label htmlFor="sg-rule-category-filter">
									<strong>Filter Category: </strong>
									<select
										id="sg-rule-category-filter"
										value={ ruleCategoryFilter }
										onChange={ ( e ) =>
											setRuleCategoryFilter(
												e.target.value
											)
										}
									>
										<option value="all">
											All Categories (
											{ declarativeRules.length })
										</option>
										<option value="license">
											License Servers
										</option>
										<option value="ai">
											AI Providers (OpenAI / Anthropic)
										</option>
										<option value="webhook">
											Webhooks &amp; Automation
										</option>
										<option value="tracking">
											Tracking &amp; Marketing
										</option>
										<option value="ecommerce">
											E-Commerce, Invoicing &amp; Shipping
										</option>
									</select>
								</label>
							</div>
						</div>

						<table
							className="widefat striped"
							style={ { marginBottom: '25px' } }
						>
							<thead>
								<tr>
									<th style={ { width: '70px' } }>Active</th>
									<th>Vendor / Source</th>
									<th>Target Domain</th>
									<th>Category</th>
									<th>Action</th>
									<th>Verification State</th>
									<th>Last Checked</th>
								</tr>
							</thead>
							<tbody>
								{ filteredRules.map( ( rule ) => {
									const badgeStyle = CATEGORY_COLORS[
										rule.category
									] || {
										bg: '#f0f6fc',
										text: '#2271b1',
									};

									return (
										<tr key={ rule.id }>
											<td>
												<label
													htmlFor={ `sg-rule-${ rule.id }` }
												>
													<input
														id={ `sg-rule-${ rule.id }` }
														type="checkbox"
														checked={
															!! rule.enabled
														}
														onChange={ ( e ) =>
															handleToggleDeclarativeRule(
																rule.id,
																e.target.checked
															)
														}
													/>
													<span className="screen-reader-text">
														Toggle { rule.source }
													</span>
												</label>
											</td>
											<td>
												<strong>{ rule.source }</strong>
											</td>
											<td>
												<code>{ rule.domain }</code>
											</td>
											<td>
												<span
													style={ {
														display: 'inline-block',
														padding: '2px 8px',
														borderRadius: '3px',
														fontSize: '11px',
														fontWeight: 600,
														textTransform:
															'uppercase',
														background:
															badgeStyle.bg,
														color: badgeStyle.text,
													} }
												>
													{ rule.category }
												</span>
											</td>
											<td>
												<code>{ rule.action }</code>
											</td>
											<td>
												<span
													style={ {
														color: '#00a32a',
														fontWeight: 600,
													} }
												>
													&#10003; { rule.test_state }
												</span>
											</td>
											<td>
												<code>
													{ rule.last_verified }
												</code>
											</td>
										</tr>
									);
								} ) }
							</tbody>
						</table>

						<table className="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row">
										<label htmlFor="sg-blocked-domains">
											Custom Blocklist (Domains)
										</label>
									</th>
									<td>
										<textarea
											id="sg-blocked-domains"
											className="large-text code"
											rows="5"
											value={
												Array.isArray(
													config.blocked_domains
												)
													? config.blocked_domains.join(
															'\n'
														)
													: ''
											}
											onChange={ ( e ) => {
												const domains = e.target.value
													.split( '\n' )
													.map( ( d ) => d.trim() )
													.filter( ( d ) => d );
												updateConfig(
													'blocked_domains',
													domains
												);
											} }
											placeholder="custom-erp.example.com&#10;crm-webhook.agency.com"
										/>
										<p className="description">
											Add one custom domain per line in
											addition to the declarative catalog
											above.
										</p>
									</td>
								</tr>
							</tbody>
						</table>
					</div>
				) }

				{ /* --- EVIDENCE LOG TAB (Phase 2) --- */ }
				{ activeTab === 'logs' && (
					<div>
						<div
							style={ {
								display: 'flex',
								justifyContent: 'space-between',
								alignItems: 'center',
								flexWrap: 'wrap',
								gap: '10px',
								marginBottom: '15px',
							} }
						>
							<div>
								<h3 style={ { margin: '0 0 4px 0' } }>
									Risk Intelligence &amp; Evidence Log
								</h3>
								<p
									className="description"
									style={ { margin: 0 } }
								>
									Real-time audit trail of outgoing emails and
									external API calls intercepted by Staging
									Guard (storing the latest 200 events).
								</p>
							</div>
							<div style={ { display: 'flex', gap: '8px' } }>
								<button
									type="button"
									className="button"
									onClick={ fetchEvidenceLogs }
									disabled={ isLoadingLogs }
								>
									{ isLoadingLogs
										? 'Refreshing...'
										: 'Refresh Log' }
								</button>
								<button
									type="button"
									className="button"
									onClick={ handleClearLogs }
									disabled={
										isLoadingLogs ||
										( logData.entries.length === 0 &&
											! logData.stats
												.total_emails_blocked &&
											! logData.stats
												.total_api_requests_mocked )
									}
								>
									Clear Evidence Log
								</button>
							</div>
						</div>

						{ /* Evidence Summary Metric Cards */ }
						<div
							style={ {
								display: 'flex',
								gap: '20px',
								flexWrap: 'wrap',
								marginBottom: '20px',
							} }
						>
							<div
								style={ {
									background: '#f6f7f7',
									padding: '12px 18px',
									border: '1px solid #dcdcde',
									borderRadius: '4px',
									minWidth: '180px',
								} }
							>
								<div
									style={ {
										fontSize: '12px',
										color: '#646970',
										textTransform: 'uppercase',
									} }
								>
									Total Emails Intercepted
								</div>
								<div
									style={ {
										fontSize: '24px',
										fontWeight: 700,
										marginTop: '4px',
										color: '#2271b1',
									} }
								>
									{ (
										logData.stats.total_emails_blocked || 0
									).toLocaleString() }
								</div>
							</div>
							<div
								style={ {
									background: '#f6f7f7',
									padding: '12px 18px',
									border: '1px solid #dcdcde',
									borderRadius: '4px',
									minWidth: '180px',
								} }
							>
								<div
									style={ {
										fontSize: '12px',
										color: '#646970',
										textTransform: 'uppercase',
									} }
								>
									Total API Calls Mocked
								</div>
								<div
									style={ {
										fontSize: '24px',
										fontWeight: 700,
										marginTop: '4px',
										color: '#00a32a',
									} }
								>
									{ (
										logData.stats
											.total_api_requests_mocked || 0
									).toLocaleString() }
								</div>
							</div>
							<div
								style={ {
									background: '#f6f7f7',
									padding: '12px 18px',
									border: '1px solid #dcdcde',
									borderRadius: '4px',
									minWidth: '200px',
								} }
							>
								<div
									style={ {
										fontSize: '12px',
										color: '#646970',
										textTransform: 'uppercase',
									} }
								>
									Last Intercepted Event
								</div>
								<div
									style={ {
										fontSize: '15px',
										fontWeight: 600,
										marginTop: '8px',
										color: '#1d2327',
									} }
								>
									{ logData.stats.last_event_at ||
										'No events recorded yet' }
								</div>
							</div>
						</div>

						{ /* Filter Bar */ }
						<div style={ { marginBottom: '12px' } }>
							<label htmlFor="sg-log-filter">
								<strong>Filter by Event Type: </strong>
								<select
									id="sg-log-filter"
									value={ logFilter }
									onChange={ ( e ) =>
										setLogFilter( e.target.value )
									}
									style={ { marginLeft: '8px' } }
								>
									<option value="all">
										All Events ({ logData.entries.length })
									</option>
									<option value="email">
										Email Quarantine Only
									</option>
									<option value="firewall">
										API Firewall Only
									</option>
								</select>
							</label>
						</div>

						{ /* Evidence Table */ }
						{ filteredEntries.length === 0 ? (
							<div
								style={ {
									padding: '24px',
									textAlign: 'center',
									background: '#f6f7f7',
									border: '1px solid #dcdcde',
									borderRadius: '4px',
									color: '#646970',
								} }
							>
								No intercepted events match the selected filter.
							</div>
						) : (
							<table className="widefat striped">
								<thead>
									<tr>
										<th>Timestamp</th>
										<th>Category</th>
										<th>Source</th>
										<th>Target (Recipient / Host)</th>
										<th>Action</th>
										<th>Details (Subject / Endpoint)</th>
										<th style={ { width: '110px' } }>
											Preview
										</th>
									</tr>
								</thead>
								<tbody>
									{ filteredEntries.map( ( item ) => (
										<tr key={ item.id }>
											<td
												style={ {
													whiteSpace: 'nowrap',
												} }
											>
												<code>{ item.timestamp }</code>
											</td>
											<td>
												<span
													style={ {
														display: 'inline-block',
														padding: '2px 8px',
														borderRadius: '3px',
														fontSize: '11px',
														fontWeight: 600,
														textTransform:
															'uppercase',
														background:
															item.type ===
															'email'
																? '#e5f5fa'
																: '#edfaef',
														color:
															item.type ===
															'email'
																? '#007cba'
																: '#008a20',
													} }
												>
													{ item.type }
												</span>
											</td>
											<td>
												<code>{ item.source }</code>
											</td>
											<td>
												<strong>{ item.target }</strong>
											</td>
											<td>
												<code>{ item.action }</code>
											</td>
											<td
												style={ {
													wordBreak: 'break-all',
												} }
											>
												{ item.details }
											</td>
											<td>
												{ item.email_preview ? (
													<button
														type="button"
														className="button button-small"
														onClick={ () => {
															setPreviewEmailEntry(
																item
															);
															setPreviewMode(
																item
																	.email_preview
																	.is_html
																	? 'html'
																	: 'raw'
															);
														} }
													>
														Preview Email
													</button>
												) : (
													<span
														style={ {
															color: '#8c8f94',
														} }
													>
														&mdash;
													</span>
												) }
											</td>
										</tr>
									) ) }
								</tbody>
							</table>
						) }

						{ previewEmailEntry &&
							previewEmailEntry.email_preview && (
								<div
									role="dialog"
									aria-modal="true"
									aria-label="Intercepted Email Preview"
									style={ {
										position: 'fixed',
										inset: 0,
										zIndex: 100000,
										background: 'rgba(0, 0, 0, 0.55)',
										display: 'flex',
										alignItems: 'center',
										justifyContent: 'center',
										padding: '20px',
									} }
								>
									<div
										style={ {
											background: '#fff',
											borderRadius: '6px',
											width: '100%',
											maxWidth: '820px',
											maxHeight: '90vh',
											display: 'flex',
											flexDirection: 'column',
											boxShadow:
												'0 12px 40px rgba(0, 0, 0, 0.25)',
											overflow: 'hidden',
										} }
									>
										<div
											style={ {
												display: 'flex',
												justifyContent: 'space-between',
												alignItems: 'center',
												padding: '14px 18px',
												borderBottom:
													'1px solid #dcdcde',
												background: '#f6f7f7',
											} }
										>
											<div>
												<strong
													style={ {
														fontSize: '15px',
													} }
												>
													{ previewEmailEntry
														.email_preview
														.subject ||
														'(no subject)' }
												</strong>
												<div
													style={ {
														fontSize: '12px',
														color: '#646970',
														marginTop: '3px',
													} }
												>
													To:{ ' ' }
													<code>
														{ previewEmailEntry
															.email_preview.to ||
															previewEmailEntry.target }
													</code>{ ' ' }
													&bull;{ ' ' }
													{
														previewEmailEntry.timestamp
													}{ ' ' }
													&bull;{ ' ' }
													<code>
														{
															previewEmailEntry.source
														}
													</code>
												</div>
											</div>
											<button
												type="button"
												className="button"
												onClick={ () =>
													setPreviewEmailEntry( null )
												}
											>
												Close
											</button>
										</div>

										<div
											style={ {
												padding: '14px 18px',
												overflowY: 'auto',
											} }
										>
											{ Array.isArray(
												previewEmailEntry.email_preview
													.headers
											) &&
												previewEmailEntry.email_preview
													.headers.length > 0 && (
													<div
														style={ {
															marginBottom:
																'12px',
															padding: '8px 12px',
															background:
																'#f6f7f7',
															border: '1px solid #e2e4e7',
															borderRadius: '4px',
															fontSize: '12px',
														} }
													>
														<strong>
															Headers:
														</strong>
														<pre
															style={ {
																margin: '4px 0 0 0',
																whiteSpace:
																	'pre-wrap',
																fontSize:
																	'11px',
															} }
														>
															{ previewEmailEntry.email_preview.headers.join(
																'\n'
															) }
														</pre>
													</div>
												) }

											{ Array.isArray(
												previewEmailEntry.email_preview
													.attachments
											) &&
												previewEmailEntry.email_preview
													.attachments.length > 0 && (
													<div
														style={ {
															marginBottom:
																'12px',
															fontSize: '12px',
														} }
													>
														<strong>
															Attachments:{ ' ' }
														</strong>
														{ previewEmailEntry.email_preview.attachments.map(
															( att, idx ) => (
																<code
																	key={ idx }
																	style={ {
																		marginRight:
																			'6px',
																	} }
																>
																	{ att }
																</code>
															)
														) }
													</div>
												) }

											<div
												style={ {
													display: 'flex',
													gap: '8px',
													marginBottom: '10px',
												} }
											>
												<button
													type="button"
													className={ `button ${
														previewMode === 'html'
															? 'button-primary'
															: ''
													}` }
													onClick={ () =>
														setPreviewMode( 'html' )
													}
												>
													Rendered HTML
												</button>
												<button
													type="button"
													className={ `button ${
														previewMode === 'raw'
															? 'button-primary'
															: ''
													}` }
													onClick={ () =>
														setPreviewMode( 'raw' )
													}
												>
													Raw Source / Text
												</button>
											</div>

											{ previewMode === 'html' ? (
												<iframe
													title="Intercepted Email HTML Preview"
													sandbox=""
													srcDoc={
														previewEmailEntry
															.email_preview.body
													}
													style={ {
														width: '100%',
														height: '360px',
														border: '1px solid #ccd0d4',
														borderRadius: '4px',
														background: '#fff',
													} }
												/>
											) : (
												<pre
													style={ {
														background: '#1d2327',
														color: '#f0f0f1',
														padding: '12px',
														borderRadius: '4px',
														height: '360px',
														overflow: 'auto',
														whiteSpace: 'pre-wrap',
														wordBreak: 'break-word',
														fontSize: '12px',
														margin: 0,
													} }
												>
													{
														previewEmailEntry
															.email_preview.body
													}
												</pre>
											) }
										</div>
									</div>
								</div>
							) }
					</div>
				) }

				{ /* --- SCANNER TAB --- */ }
				{ activeTab === 'scanner' && (
					<div>
						<h3>
							Pre-Flight Database Scanner &amp; Smart Replacer
							{ ! editionInfo.is_pro && (
								<span style={ PRO_BADGE_STYLE }>PRO</span>
							) }
						</h3>
						<p
							className="description"
							style={ { marginBottom: '15px' } }
						>
							Serialization-aware and Elementor/JSON-escaped safe
							search &amp; replace across <code>wp_options</code>,
							<code>wp_posts</code> (excluding <code>guid</code>),
							and <code>wp_postmeta</code>.
						</p>

						{ ! editionInfo.is_pro && (
							<div
								className="notice notice-warning inline"
								style={ { marginBottom: '15px' } }
							>
								<p>
									<strong>WP Staging Guard Pro:</strong> The
									Serialization-Aware Pre-Flight Database
									Scanner is unlocked in the Pro &amp; Agency
									editions.
								</p>
							</div>
						) }

						<table className="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row">
										<label htmlFor="sg-scan-search">
											Search For (Staging URL / Text)
										</label>
									</th>
									<td>
										<input
											id="sg-scan-search"
											type="text"
											className="regular-text code"
											value={ scannerInput.search }
											disabled={
												scanState.isRunning ||
												! editionInfo.is_pro
											}
											onChange={ ( e ) =>
												updateScannerInput(
													'search',
													e.target.value
												)
											}
											placeholder="https://staging.example.com"
										/>
										<p className="description">
											Minimum 3 characters. Forward
											slashes are automatically matched in
											JSON-escaped format (
											<code>https:\/\/...</code>) as well.
										</p>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-scan-replace">
											Replace With (Production URL / Text)
										</label>
									</th>
									<td>
										<input
											id="sg-scan-replace"
											type="text"
											className="regular-text code"
											value={ scannerInput.replace }
											disabled={
												scanState.isRunning ||
												! editionInfo.is_pro
											}
											onChange={ ( e ) =>
												updateScannerInput(
													'replace',
													e.target.value
												)
											}
											placeholder="https://example.com"
										/>
										<p className="description">
											Optional during a Dry Run audit;
											required when executing a Live
											Replace.
										</p>
									</td>
								</tr>
								<tr>
									<th scope="row">Execution Mode</th>
									<td>
										<label htmlFor="sg-scan-dry-run">
											<input
												id="sg-scan-dry-run"
												type="checkbox"
												checked={
													!! scannerInput.dry_run
												}
												disabled={
													scanState.isRunning ||
													! editionInfo.is_pro
												}
												onChange={ ( e ) =>
													updateScannerInput(
														'dry_run',
														e.target.checked
													)
												}
											/>
											<strong>
												Dry Run (Safe Audit Mode)
											</strong>{ ' ' }
											— Scan and preview matches without
											modifying the database.
										</label>
									</td>
								</tr>
							</tbody>
						</table>

						{ /* Action Buttons */ }
						<div
							style={ {
								marginTop: '15px',
								display: 'flex',
								gap: '10px',
								alignItems: 'center',
							} }
						>
							<button
								type="button"
								className={ `button ${
									scannerInput.dry_run
										? 'button-primary'
										: 'button-secondary'
								}` }
								style={
									! scannerInput.dry_run
										? {
												background: '#d63638',
												borderColor: '#d63638',
												color: '#fff',
											}
										: {}
								}
								onClick={ handleStartScan }
								disabled={
									scanState.isRunning || ! editionInfo.is_pro
								}
							>
								{ scanButtonText }
							</button>

							{ scanState.isRunning && (
								<button
									type="button"
									className="button"
									onClick={ handleStopScan }
								>
									Stop Scan
								</button>
							) }
						</div>

						{ /* Live Progress & Metrics Panel */ }
						{ ( scanState.isRunning ||
							scanState.isCompleted ||
							scanState.rowsScanned > 0 ) && (
							<div
								style={ {
									marginTop: '25px',
									padding: '15px',
									background: '#f6f7f7',
									border: '1px solid #dcdcde',
									borderRadius: '4px',
								} }
							>
								<div
									style={ {
										display: 'flex',
										justifyContent: 'space-between',
										marginBottom: '8px',
										fontWeight: 600,
									} }
								>
									<span>
										{ scanState.isRunning
											? `Scanning table: wp_${ scanState.currentTable }...`
											: 'Scan Summary' }
									</span>
									<span>{ progressPercent }%</span>
								</div>

								{ /* Progress Bar */ }
								<div
									style={ {
										width: '100%',
										height: '10px',
										background: '#dcdcde',
										borderRadius: '5px',
										overflow: 'hidden',
										marginBottom: '15px',
									} }
								>
									<div
										style={ {
											width: `${ progressPercent }%`,
											height: '100%',
											background: scannerInput.dry_run
												? '#2271b1'
												: '#00a32a',
											transition:
												'width 0.25s ease-in-out',
										} }
									/>
								</div>

								{ /* Metric Cards */ }
								<div
									style={ {
										display: 'flex',
										gap: '20px',
										flexWrap: 'wrap',
									} }
								>
									<div
										style={ {
											background: '#fff',
											padding: '10px 16px',
											border: '1px solid #dcdcde',
											borderRadius: '4px',
											minWidth: '150px',
										} }
									>
										<div
											style={ {
												fontSize: '12px',
												color: '#646970',
												textTransform: 'uppercase',
											} }
										>
											Rows Scanned
										</div>
										<div
											style={ {
												fontSize: '22px',
												fontWeight: 700,
												marginTop: '4px',
											} }
										>
											{ scanState.rowsScanned.toLocaleString() }
										</div>
									</div>
									<div
										style={ {
											background: '#fff',
											padding: '10px 16px',
											border: '1px solid #dcdcde',
											borderRadius: '4px',
											minWidth: '150px',
										} }
									>
										<div
											style={ {
												fontSize: '12px',
												color: '#646970',
												textTransform: 'uppercase',
											} }
										>
											Matches Found
										</div>
										<div
											style={ {
												fontSize: '22px',
												fontWeight: 700,
												marginTop: '4px',
												color:
													scanState.matchesFound > 0
														? '#d63638'
														: '#00a32a',
											} }
										>
											{ scanState.matchesFound.toLocaleString() }
										</div>
									</div>
									<div
										style={ {
											background: '#fff',
											padding: '10px 16px',
											border: '1px solid #dcdcde',
											borderRadius: '4px',
											minWidth: '150px',
										} }
									>
										<div
											style={ {
												fontSize: '12px',
												color: '#646970',
												textTransform: 'uppercase',
											} }
										>
											Rows Updated
										</div>
										<div
											style={ {
												fontSize: '22px',
												fontWeight: 700,
												marginTop: '4px',
												color: '#2271b1',
											} }
										>
											{ scanState.rowsUpdated.toLocaleString() }
										</div>
									</div>
								</div>

								{ /* Sample Matches Table */ }
								{ scanState.samples.length > 0 && (
									<div style={ { marginTop: '20px' } }>
										<h4 style={ { marginBottom: '8px' } }>
											Match Preview{ ' ' }
											{ scanState.samples.length >=
											MAX_UI_SAMPLES
												? `(Showing first ${ MAX_UI_SAMPLES } affected fields)`
												: `(${ scanState.samples.length } affected fields)` }
										</h4>
										<table
											className="widefat striped"
											style={ { background: '#fff' } }
										>
											<thead>
												<tr>
													<th>Table</th>
													<th>Row ID</th>
													<th>Column</th>
													<th>
														Identifier (Option /
														Post / Meta Key)
													</th>
													<th>Occurrences</th>
												</tr>
											</thead>
											<tbody>
												{ scanState.samples.map(
													( item, idx ) => (
														<tr
															key={ `${ item.table }-${ item.row_id }-${ item.column }-${ idx }` }
														>
															<td>
																<code>
																	wp_
																	{
																		item.table
																	}
																</code>
															</td>
															<td>
																<code>
																	#
																	{
																		item.row_id
																	}
																</code>
															</td>
															<td>
																<code>
																	{
																		item.column
																	}
																</code>
															</td>
															<td>
																{ item.identifier || (
																	<em>
																		(no
																		label)
																	</em>
																) }
															</td>
															<td>
																<strong>
																	{
																		item.matches
																	}
																</strong>
															</td>
														</tr>
													)
												) }
											</tbody>
										</table>
									</div>
								) }
							</div>
						) }
					</div>
				) }

				{ /* --- PRE-LAUNCH CHECKLIST TAB (Phase 7) --- */ }
				{ activeTab === 'checklist' && (
					<div>
						<div
							style={ {
								display: 'flex',
								justifyContent: 'space-between',
								alignItems: 'center',
								flexWrap: 'wrap',
								gap: '12px',
								marginBottom: '15px',
							} }
						>
							<div>
								<h3 style={ { margin: '0 0 4px 0' } }>
									Pre-Launch Handover &amp; Readiness
									Checklist
								</h3>
								<p
									className="description"
									style={ { margin: 0 } }
								>
									Verify SEO indexability, email delivery,
									payment gateway live status, and SSL before
									handing the site over to the client.
								</p>
							</div>
							<div style={ { display: 'flex', gap: '8px' } }>
								<button
									type="button"
									className="button"
									onClick={ fetchChecklist }
									disabled={
										isLoadingChecklist || isGoingLive
									}
								>
									{ isLoadingChecklist
										? 'Checking...'
										: 'Re-Run Audit' }
								</button>
								<button
									type="button"
									className="button button-primary"
									onClick={ handleExecuteGoLive }
									disabled={
										isGoingLive || isLoadingChecklist
									}
								>
									{ isGoingLive
										? 'Switching to Production...'
										: 'Prepare for Launch (Switch to Production Mode)' }
								</button>
							</div>
						</div>

						{ /* Launch Readiness Score Banner */ }
						<div
							style={ {
								padding: '15px',
								background: '#f6f7f7',
								border: '1px solid #dcdcde',
								borderRadius: '4px',
								marginBottom: '20px',
							} }
						>
							<div
								style={ {
									display: 'flex',
									justifyContent: 'space-between',
									marginBottom: '8px',
									fontWeight: 600,
								} }
							>
								<span>
									Launch Readiness Score:{ ' ' }
									{ checklistData.passed_count } /{ ' ' }
									{ checklistData.total_count } Checks Passed
								</span>
								<span>{ checklistData.readiness_score }%</span>
							</div>
							<div
								style={ {
									width: '100%',
									height: '10px',
									background: '#dcdcde',
									borderRadius: '5px',
									overflow: 'hidden',
								} }
							>
								<div
									style={ {
										width: `${ checklistData.readiness_score }%`,
										height: '100%',
										background: checklistData.all_passed
											? '#00a32a'
											: '#dba617',
										transition: 'width 0.25s ease-in-out',
									} }
								/>
							</div>
						</div>

						{ /* Checklist Audit Table */ }
						<table className="widefat striped">
							<thead>
								<tr>
									<th style={ { width: '150px' } }>Status</th>
									<th>Audit Check</th>
									<th>Current State</th>
									<th>Agency Recommendation</th>
								</tr>
							</thead>
							<tbody>
								{ checklistData.items.map( ( item ) => {
									const st =
										CHECKLIST_STATUS_STYLE[ item.status ] ||
										CHECKLIST_STATUS_STYLE.warning;

									return (
										<tr key={ item.id }>
											<td>
												<span
													style={ {
														display: 'inline-block',
														padding: '3px 8px',
														borderRadius: '3px',
														fontSize: '11px',
														fontWeight: 700,
														background: st.bg,
														color: st.text,
													} }
												>
													{ st.label }
												</span>
											</td>
											<td>
												<strong>{ item.title }</strong>
											</td>
											<td>
												<code>
													{ item.current_value }
												</code>
											</td>
											<td>{ item.recommendation }</td>
										</tr>
									);
								} ) }
							</tbody>
						</table>
					</div>
				) }

				{ /* --- GDPR PRIVACY SANITIZER TAB (Phase 8) --- */ }
				{ activeTab === 'sanitizer' && (
					<div>
						<h3>
							Database Privacy Sanitizer (GDPR Anonymizer)
							{ ! editionInfo.is_pro && (
								<span style={ PRO_BADGE_STYLE }>PRO</span>
							) }
						</h3>
						<p
							className="description"
							style={ { marginBottom: '15px' } }
						>
							Irreversibly anonymize customer Personal
							Identifiable Information (PII) in{ ' ' }
							<code>wp_users</code>, <code>wp_usermeta</code>,
							WooCommerce order metadata, and{ ' ' }
							<code>wp_comments</code> before granting staging
							access to external developers. Administrator
							accounts are strictly preserved.
						</p>

						{ ! editionInfo.is_pro && (
							<div
								className="notice notice-warning inline"
								style={ { marginBottom: '15px' } }
							>
								<p>
									<strong>WP Staging Guard Pro:</strong> The
									GDPR Database Privacy Sanitizer is unlocked
									in the Pro &amp; Agency editions.
								</p>
							</div>
						) }

						<table className="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row">Target Data Scopes</th>
									<td>
										<div
											style={ {
												display: 'flex',
												flexDirection: 'column',
												gap: '8px',
											} }
										>
											<label htmlFor="sg-sanitize-users">
												<input
													id="sg-sanitize-users"
													type="checkbox"
													disabled={
														sanitizerState.isRunning ||
														! editionInfo.is_pro
													}
													checked={
														!! sanitizerInput.sanitize_users
													}
													onChange={ ( e ) =>
														updateSanitizerInput(
															'sanitize_users',
															e.target.checked
														)
													}
												/>
												<strong>
													Non-Admin WordPress Users
													&amp; Usermeta
												</strong>{ ' ' }
												(Replaces emails with{ ' ' }
												<code>
													user_ID@sanitized.invalid
												</code>
												, resets passwords, masks names
												&amp; billing/shipping
												addresses. All Administrator
												accounts are skipped.)
											</label>

											<label htmlFor="sg-sanitize-orders">
												<input
													id="sg-sanitize-orders"
													type="checkbox"
													disabled={
														sanitizerState.isRunning ||
														! editionInfo.is_pro
													}
													checked={
														!! sanitizerInput.sanitize_orders
													}
													onChange={ ( e ) =>
														updateSanitizerInput(
															'sanitize_orders',
															e.target.checked
														)
													}
												/>
												<strong>
													WooCommerce Order Customer
													PII (Classic &amp; HPOS)
												</strong>{ ' ' }
												(Masks{ ' ' }
												<code>_billing_email</code>,
												names, phone numbers, street
												addresses, and{ ' ' }
												<code>
													_customer_ip_address
												</code>{ ' ' }
												across <code>wp_postmeta</code>{ ' ' }
												and HPOS <code>wc_orders</code>{ ' ' }
												/{ ' ' }
												<code>wc_order_addresses</code>
												.)
											</label>

											<label htmlFor="sg-sanitize-comments">
												<input
													id="sg-sanitize-comments"
													type="checkbox"
													disabled={
														sanitizerState.isRunning ||
														! editionInfo.is_pro
													}
													checked={
														!! sanitizerInput.sanitize_comments
													}
													onChange={ ( e ) =>
														updateSanitizerInput(
															'sanitize_comments',
															e.target.checked
														)
													}
												/>
												<strong>
													Comments &amp; Order Notes
													Author PII
												</strong>{ ' ' }
												(Masks author name, email, URL,
												and IP address in{ ' ' }
												<code>wp_comments</code>.)
											</label>
										</div>
									</td>
								</tr>
								<tr>
									<th scope="row">Execution Mode</th>
									<td>
										<label htmlFor="sg-sanitizer-dry-run">
											<input
												id="sg-sanitizer-dry-run"
												type="checkbox"
												disabled={
													sanitizerState.isRunning ||
													! editionInfo.is_pro
												}
												checked={
													!! sanitizerInput.dry_run
												}
												onChange={ ( e ) =>
													updateSanitizerInput(
														'dry_run',
														e.target.checked
													)
												}
											/>
											<strong>
												Dry Run (Safe Preview Mode)
											</strong>{ ' ' }
											— Count and preview PII records
											without mutating the database.
										</label>
									</td>
								</tr>
								{ ! sanitizerInput.dry_run && (
									<tr>
										<th scope="row">
											<label htmlFor="sg-sanitizer-confirm">
												Safety Confirmation Gate
											</label>
										</th>
										<td>
											<input
												id="sg-sanitizer-confirm"
												type="text"
												className="regular-text code"
												disabled={
													sanitizerState.isRunning ||
													! editionInfo.is_pro
												}
												value={
													sanitizerInput.confirm_text
												}
												onChange={ ( e ) =>
													updateSanitizerInput(
														'confirm_text',
														e.target.value
													)
												}
												placeholder="Type SANITIZE to confirm"
											/>
											<p
												className="description"
												style={ { color: '#d63638' } }
											>
												Live GDPR sanitization is
												irreversible. Type{ ' ' }
												<strong>SANITIZE</strong> in
												uppercase above to enable live
												execution.
											</p>
										</td>
									</tr>
								) }
							</tbody>
						</table>

						{ /* Action Buttons */ }
						<div
							style={ {
								marginTop: '15px',
								display: 'flex',
								gap: '10px',
								alignItems: 'center',
							} }
						>
							<button
								type="button"
								className={ `button ${
									sanitizerInput.dry_run
										? 'button-primary'
										: 'button-secondary'
								}` }
								style={
									! sanitizerInput.dry_run
										? {
												background: '#d63638',
												borderColor: '#d63638',
												color: '#fff',
											}
										: {}
								}
								onClick={ handleStartSanitizer }
								disabled={
									sanitizerState.isRunning ||
									! editionInfo.is_pro
								}
							>
								{ sanitizerButtonText }
							</button>

							{ sanitizerState.isRunning && (
								<button
									type="button"
									className="button"
									onClick={ handleStopSanitizer }
								>
									Stop Sanitizer
								</button>
							) }
						</div>

						{ /* Live Progress & Metrics Panel */ }
						{ ( sanitizerState.isRunning ||
							sanitizerState.isCompleted ||
							sanitizerState.rowsInspected > 0 ) && (
							<div
								style={ {
									marginTop: '25px',
									padding: '15px',
									background: '#f6f7f7',
									border: '1px solid #dcdcde',
									borderRadius: '4px',
								} }
							>
								<div
									style={ {
										display: 'flex',
										justifyContent: 'space-between',
										marginBottom: '8px',
										fontWeight: 600,
									} }
								>
									<span>
										{ sanitizerState.isRunning
											? `Processing scope: ${ sanitizerState.currentStep }...`
											: 'GDPR Sanitization Summary' }
									</span>
									<span>{ sanitizerProgressPercent }%</span>
								</div>

								{ /* Progress Bar */ }
								<div
									style={ {
										width: '100%',
										height: '10px',
										background: '#dcdcde',
										borderRadius: '5px',
										overflow: 'hidden',
										marginBottom: '15px',
									} }
								>
									<div
										style={ {
											width: `${ sanitizerProgressPercent }%`,
											height: '100%',
											background: sanitizerInput.dry_run
												? '#2271b1'
												: '#00a32a',
											transition:
												'width 0.25s ease-in-out',
										} }
									/>
								</div>

								{ /* Metric Cards */ }
								<div
									style={ {
										display: 'flex',
										gap: '20px',
										flexWrap: 'wrap',
									} }
								>
									<div
										style={ {
											background: '#fff',
											padding: '10px 16px',
											border: '1px solid #dcdcde',
											borderRadius: '4px',
											minWidth: '150px',
										} }
									>
										<div
											style={ {
												fontSize: '12px',
												color: '#646970',
												textTransform: 'uppercase',
											} }
										>
											Records Inspected
										</div>
										<div
											style={ {
												fontSize: '22px',
												fontWeight: 700,
												marginTop: '4px',
											} }
										>
											{ sanitizerState.rowsInspected.toLocaleString() }
										</div>
									</div>
									<div
										style={ {
											background: '#fff',
											padding: '10px 16px',
											border: '1px solid #dcdcde',
											borderRadius: '4px',
											minWidth: '150px',
										} }
									>
										<div
											style={ {
												fontSize: '12px',
												color: '#646970',
												textTransform: 'uppercase',
											} }
										>
											PII Records Found
										</div>
										<div
											style={ {
												fontSize: '22px',
												fontWeight: 700,
												marginTop: '4px',
												color:
													sanitizerState.piiFound > 0
														? '#d63638'
														: '#00a32a',
											} }
										>
											{ sanitizerState.piiFound.toLocaleString() }
										</div>
									</div>
									<div
										style={ {
											background: '#fff',
											padding: '10px 16px',
											border: '1px solid #dcdcde',
											borderRadius: '4px',
											minWidth: '150px',
										} }
									>
										<div
											style={ {
												fontSize: '12px',
												color: '#646970',
												textTransform: 'uppercase',
											} }
										>
											Records Anonymized
										</div>
										<div
											style={ {
												fontSize: '22px',
												fontWeight: 700,
												marginTop: '4px',
												color: '#2271b1',
											} }
										>
											{ sanitizerState.rowsSanitized.toLocaleString() }
										</div>
									</div>
								</div>

								{ /* Sample Preview Table */ }
								{ sanitizerState.samples.length > 0 && (
									<div style={ { marginTop: '20px' } }>
										<h4 style={ { marginBottom: '8px' } }>
											Anonymization Preview{ ' ' }
											{ sanitizerState.samples.length >=
											MAX_UI_SAMPLES
												? `(Showing first ${ MAX_UI_SAMPLES } PII records)`
												: `(${ sanitizerState.samples.length } PII records)` }
										</h4>
										<table
											className="widefat striped"
											style={ { background: '#fff' } }
										>
											<thead>
												<tr>
													<th>Scope</th>
													<th>Record ID</th>
													<th>Target Field</th>
													<th>Masked Output</th>
												</tr>
											</thead>
											<tbody>
												{ sanitizerState.samples.map(
													( item, idx ) => (
														<tr
															key={ `${ item.scope }-${ item.record_id }-${ idx }` }
														>
															<td>
																<code>
																	{
																		item.scope
																	}
																</code>
															</td>
															<td>
																<code>
																	#
																	{
																		item.record_id
																	}
																</code>
															</td>
															<td>
																<code>
																	{
																		item.field
																	}
																</code>
															</td>
															<td>
																<code>
																	{
																		item.replacement
																	}
																</code>
															</td>
														</tr>
													)
												) }
											</tbody>
										</table>
									</div>
								) }
							</div>
						) }
					</div>
				) }

				{ /* --- AGENCY HUB & WHITE-LABEL TAB (Phase 9) --- */ }
				{ activeTab === 'hub' && (
					<div>
						<h3>
							Agency Hub Connector &amp; White-Labeling
							{ ! editionInfo.is_pro && (
								<span style={ PRO_BADGE_STYLE }>AGENCY</span>
							) }
						</h3>
						<p
							className="description"
							style={ { marginBottom: '15px' } }
						>
							Connect this staging instance to your centralized
							Agency Hub dashboard using HMAC-SHA256 signed
							telemetry, and customize the plugin branding for
							client handovers.
						</p>

						<table className="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row">Agency Hub Telemetry</th>
									<td>
										<label htmlFor="sg-hub-enabled">
											<input
												id="sg-hub-enabled"
												type="checkbox"
												disabled={
													! editionInfo.is_pro
												}
												checked={
													!! config.hub_enabled
												}
												onChange={ ( e ) =>
													updateConfig(
														'hub_enabled',
														e.target.checked
													)
												}
											/>
											Enable remote status pulls (
											<code>{ hubStatusApiUrl }</code>)
											and signed Heartbeat dispatches.
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-hub-endpoint-url">
											Agency Hub Webhook / API URL
										</label>
									</th>
									<td>
										<input
											id="sg-hub-endpoint-url"
											type="url"
											className="regular-text code"
											disabled={ ! editionInfo.is_pro }
											value={
												config.hub_endpoint_url || ''
											}
											onChange={ ( e ) =>
												updateConfig(
													'hub_endpoint_url',
													e.target.value
												)
											}
											placeholder="https://hub.your-agency.com/wp-json/sg-hub/v1/heartbeat"
										/>
										<p className="description">
											Optional destination URL for push
											heartbeats. Leave blank to test and
											inspect the signed telemetry payload
											locally.
										</p>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-hub-secret-key">
											Hub Shared Secret Key (HMAC-SHA256)
										</label>
									</th>
									<td>
										<div
											style={ {
												display: 'flex',
												gap: '8px',
												alignItems: 'center',
												flexWrap: 'wrap',
											} }
										>
											<input
												id="sg-hub-secret-key"
												type="text"
												className="regular-text code"
												disabled={
													! editionInfo.is_pro
												}
												value={
													config.hub_secret_key || ''
												}
												onChange={ ( e ) =>
													updateConfig(
														'hub_secret_key',
														e.target.value
													)
												}
												placeholder="Minimum 16 characters"
											/>
											<button
												type="button"
												className="button"
												disabled={
													! editionInfo.is_pro
												}
												onClick={
													handleGenerateHubSecret
												}
											>
												Generate Secret Key
											</button>
											<button
												type="button"
												className="button button-secondary"
												disabled={
													! editionInfo.is_pro ||
													isPingingHub
												}
												onClick={ handleTestHubPing }
											>
												{ isPingingHub
													? 'Dispatching...'
													: 'Test Heartbeat & Preview Payload' }
											</button>
										</div>
										<p className="description">
											Used to sign outbound{ ' ' }
											<code>X-SG-Hub-Signature</code>{ ' ' }
											packets and authenticate inbound{ ' ' }
											<code>X-SG-Hub-Secret</code> status
											pulls.
										</p>
									</td>
								</tr>
							</tbody>
						</table>

						{ hubPreviewResult && (
							<div
								style={ {
									marginTop: '10px',
									marginBottom: '25px',
									padding: '15px',
									background: '#f6f7f7',
									border: '1px solid #dcdcde',
									borderRadius: '4px',
								} }
							>
								<div
									style={ {
										marginBottom: '8px',
										fontWeight: 600,
									} }
								>
									{ hubPreviewResult.status_label } —{ ' ' }
									<code>
										X-SG-Hub-Signature:{ ' ' }
										{ hubPreviewResult.signature }
									</code>
								</div>
								<pre
									style={ {
										background: '#1d2327',
										color: '#50fa7b',
										padding: '12px',
										borderRadius: '4px',
										overflowX: 'auto',
										fontSize: '12px',
										margin: 0,
									} }
								>
									{ JSON.stringify(
										hubPreviewResult.payload,
										null,
										2
									) }
								</pre>
							</div>
						) }

						<hr style={ { margin: '20px 0' } } />

						<h3>Agency White-Label Branding</h3>
						<table className="form-table" role="presentation">
							<tbody>
								<tr>
									<th scope="row">Enable White-Label Mode</th>
									<td>
										<label htmlFor="sg-whitelabel-enabled">
											<input
												id="sg-whitelabel-enabled"
												type="checkbox"
												disabled={
													! editionInfo.is_pro
												}
												checked={
													!! config.whitelabel_enabled
												}
												onChange={ ( e ) =>
													updateConfig(
														'whitelabel_enabled',
														e.target.checked
													)
												}
											/>
											Replace plugin title in the WP Admin
											sidebar and Control Panel header
											with your agency brand.
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-whitelabel-name">
											Custom Brand Name
										</label>
									</th>
									<td>
										<input
											id="sg-whitelabel-name"
											type="text"
											className="regular-text"
											disabled={ ! editionInfo.is_pro }
											value={
												config.whitelabel_name || ''
											}
											onChange={ ( e ) =>
												updateConfig(
													'whitelabel_name',
													e.target.value
												)
											}
											placeholder="21st Century Agency Shield"
										/>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-whitelabel-support">
											Agency Support Portal URL
										</label>
									</th>
									<td>
										<input
											id="sg-whitelabel-support"
											type="url"
											className="regular-text code"
											disabled={ ! editionInfo.is_pro }
											value={
												config.whitelabel_support_url ||
												''
											}
											onChange={ ( e ) =>
												updateConfig(
													'whitelabel_support_url',
													e.target.value
												)
											}
											placeholder="https://21stcenturywebsites.hu/support"
										/>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-whitelabel-logo">
											Agency Company Logo
										</label>
									</th>
									<td>
										<div
											style={ {
												display: 'flex',
												alignItems: 'center',
												gap: '8px',
												flexWrap: 'wrap',
											} }
										>
											<input
												id="sg-whitelabel-logo"
												type="url"
												className="regular-text code"
												disabled={
													! editionInfo.is_pro
												}
												value={
													config.whitelabel_logo_url ||
													''
												}
												onChange={ ( e ) =>
													updateConfig(
														'whitelabel_logo_url',
														e.target.value
													)
												}
												placeholder="https://agency.example/logo.png"
											/>
											<button
												type="button"
												className="button"
												disabled={
													! editionInfo.is_pro
												}
												onClick={
													handleOpenMediaLibrary
												}
											>
												Select from Media Library
											</button>
											{ config.whitelabel_logo_url && (
												<button
													type="button"
													className="button"
													disabled={
														! editionInfo.is_pro
													}
													onClick={ () =>
														updateConfig(
															'whitelabel_logo_url',
															''
														)
													}
												>
													Clear Logo
												</button>
											) }
										</div>
										<p className="description">
											Displayed next to your agency title
											in the Control Panel header
											(recommended height: 40px, PNG/SVG).
										</p>
										{ config.whitelabel_logo_url && (
											<div
												style={ {
													marginTop: '10px',
													padding: '10px 14px',
													display: 'inline-block',
													background:
														config.whitelabel_header_bg ||
														DEFAULT_HEADER_BG,
													border: '1px solid #ccd0d4',
													borderRadius: '4px',
												} }
											>
												<img
													src={
														config.whitelabel_logo_url
													}
													alt="Agency logo preview"
													style={ {
														maxHeight: '40px',
														maxWidth: '200px',
														width: 'auto',
														objectFit: 'contain',
														display: 'block',
													} }
												/>
											</div>
										) }
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-whitelabel-primary-color">
											Primary Brand Color
										</label>
									</th>
									<td>
										<div
											style={ {
												display: 'flex',
												alignItems: 'center',
												gap: '8px',
											} }
										>
											<input
												id="sg-whitelabel-primary-color"
												type="color"
												disabled={
													! editionInfo.is_pro
												}
												value={
													/^#[0-9a-fA-F]{6}$/.test(
														config.whitelabel_primary_color ||
															''
													)
														? config.whitelabel_primary_color
														: DEFAULT_PRIMARY_COLOR
												}
												onChange={ ( e ) =>
													updateConfig(
														'whitelabel_primary_color',
														e.target.value
													)
												}
												style={ {
													width: '44px',
													height: '32px',
													padding: '2px',
													cursor: 'pointer',
												} }
											/>
											<input
												type="text"
												aria-label="Primary Brand Color Hex"
												className="small-text code"
												disabled={
													! editionInfo.is_pro
												}
												value={
													config.whitelabel_primary_color ||
													DEFAULT_PRIMARY_COLOR
												}
												onChange={ ( e ) =>
													updateConfig(
														'whitelabel_primary_color',
														e.target.value
													)
												}
												placeholder="#2271b1"
												style={ { width: '90px' } }
											/>
										</div>
										<p className="description">
											Used for header accent border,
											active navigation tab highlight, and
											primary action buttons.
										</p>
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label htmlFor="sg-whitelabel-header-bg">
											Header Background Color
										</label>
									</th>
									<td>
										<div
											style={ {
												display: 'flex',
												alignItems: 'center',
												gap: '8px',
												flexWrap: 'wrap',
											} }
										>
											<input
												id="sg-whitelabel-header-bg"
												type="color"
												disabled={
													! editionInfo.is_pro
												}
												value={
													/^#[0-9a-fA-F]{6}$/.test(
														config.whitelabel_header_bg ||
															''
													)
														? config.whitelabel_header_bg
														: DEFAULT_HEADER_BG
												}
												onChange={ ( e ) =>
													updateConfig(
														'whitelabel_header_bg',
														e.target.value
													)
												}
												style={ {
													width: '44px',
													height: '32px',
													padding: '2px',
													cursor: 'pointer',
												} }
											/>
											<input
												type="text"
												aria-label="Header Background Color Hex"
												className="small-text code"
												disabled={
													! editionInfo.is_pro
												}
												value={
													config.whitelabel_header_bg ||
													DEFAULT_HEADER_BG
												}
												onChange={ ( e ) =>
													updateConfig(
														'whitelabel_header_bg',
														e.target.value
													)
												}
												placeholder="#ffffff"
												style={ { width: '90px' } }
											/>
											<button
												type="button"
												className="button"
												disabled={
													! editionInfo.is_pro
												}
												onClick={
													handleResetBrandColors
												}
											>
												Reset Default Colors
											</button>
										</div>
										<p className="description">
											Background color of the Control
											Panel header bar. Text contrast is
											adjusted automatically.
										</p>
									</td>
								</tr>
							</tbody>
						</table>
					</div>
				) }
			</div>

			{ /* Edge Case 2: Show Global Save Configuration button on Shield, Firewall & Agency Hub tabs */ }
			{ ( activeTab === 'shield' ||
				activeTab === 'firewall' ||
				activeTab === 'hub' ) && (
				<p className="submit">
					<button
						type="button"
						className="button button-primary"
						style={
							isWhiteLabeled
								? {
										background: brandPrimaryColor,
										borderColor: brandPrimaryColor,
										color: brandPrimaryText,
									}
								: undefined
						}
						onClick={ handleSave }
						disabled={ isSaving }
					>
						{ isSaving ? 'Saving...' : 'Save Configuration' }
					</button>
				</p>
			) }
		</div>
	);
};

document.addEventListener( 'DOMContentLoaded', () => {
	const rootElement = document.getElementById( 'sg-react-app-root' );
	if ( rootElement ) {
		render( <App />, rootElement );
	}
} );
