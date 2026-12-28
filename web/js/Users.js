/**
 * Users plugin's front end code
 *
 * @module Users
 * @class Users
 */
"use strict";

/* jshint -W014 */
(function (Q, $) {
	var Users = Q.Users = Q.plugins.Users = {
		info: {}, // this gets filled when a user logs in
		apps: {}, // this info gets added by the server, on the page
		browserApps: {}, // this info gets added by the server, on the page
		connected: {}, // check this to see if you are connected to a platform
		icon: {
			defaultSize: 40 // might be overridden, but is required by some tools
		},
		roles: {},
		urls: {},
		authPayload: {},
		beforeDefineAuthenticateMethods: new Q.Event()
	};
    
	var dc = Q.extend.dontCopy;
	dc["Q.Users.User"] = true;

	/**
	 * Text for Users plugin, will be overridden by loaded language file
	 * @property Q.text.Users
	 * @type {Object}
	 */
	Q.text.Users = {

		avatar: {
			Someone: "Someone"
		},

		dialogs: {
			Apply: "Continue"
		},

		identifier: {
			types: {
				Email: "Email",
				Mobile: "Mobile",
				Web3: "Web3"
			}
		},

		platforms: {
			Wallet: "Wallet",
			Broadcast: "Broadcast"
		},

		login: {
			title: 'Welcome',
			directions: {
				"GetStarted": "Where should we send notifications?",
				"NoRegister": "Log in if you have an account.",
				"WasInvited": "What's the best way to reach you?"
			},
			explanation: null,
			goButton: "&#10132",
			passphrase: 'Enter your pass phrase:',
			loginButton: "Get Started",
			registerButton: "Get Started",
			resendButton: "Send Activation Message",
			forgot: "Forgot it?",
			resendConfirm: "Do you want to send a message to reset your passphrase?",
			resendSuccess: "Check for a message to reset your passphrase",
			resendClose: "Close",
			noPassphrase: "Before you can log in, you must set a pass phrase by clicking the link in your activation message.",
			notVerified: "You must send yourself an activation message in order to log in.",
			emailExists: "Did you try to register with this email before? If so, check your inbox to activate your account. <a href='#resend' class='Q_button Users_activation_resend'>Click to re-send the message</a>",
			mobileExists: "Did you try to register with this mobile number before? If so, check your SMS to activate your account. <a href='#resend' class='Q_button Users_activation_resend'>Click to re-send the message</a>",
			usingOther: "or you can ",
			orConnectPlatforms: "or connect using:",
			connectPlatforms: "How do you want to connect?",
			web3Src: null,
			prompt: "Choose a username:",
			newUser: "or create a new account below",
			placeholders: {
				identifier: "your mobile # or email",
				mobile: "enter your mobile #",
				email: "enter your email address",
				username: "use letters and numbers only"
			},
			maxlengths: {
				identifier: 100,
				username: 32,
				passphrase: 100
			},
			confirmTerms: "Accept the Terms of Service?",
			picTooltip: "You can change this picture later",
			web3: {
				ConnectWallet: "Connect Wallet",
				alt: "log in with wallet",
				payload: "Log into {{host}} at time {{timestamp}}",
				alert: {
					title: "Redirecting to Wallet",
					content: "Once you close this dialog, you'll be taken to your wallet. After you sign in, return to this page.",
				}
			}
		},

		setIdentifier: {
			title: "Add a way to log in",
			sendMessage: "Send Activation Message",
			placeholders: {
				identifier: "enter your mobile # or email",
				mobile: "enter your mobile number",
				email: "enter your email address",
				username: "username"
			}
		},

		prompt: {
			title: "{{Platform}} Account",
			areUsing: "You are using {{platform}} as",
			noLongerUsing: "You are no longer connected to {{platform}} as",
			doAuth: "Log in with this account",
			doSwitch: "Switch to this account"
		},

		clipboard: {
			Copied: "Copied! Now you can paste it anywhere."
		},

		authorize: {
			mustAgree: "First you must agree to the terms."
		},

		labels: {
			addToPhonebook: "Add To My Phone Contacts",
			addLabel: "New Relationship",
			"prompt": "Give it a name"
		},

		web3: {
			PasteAddress: "Paste a valid Web3 address"
		}

	};

	var priv = {};

	/**
	 * This event is fired if an error occurs in any Users function
	 * @event onError
	 * @param {Mixed} err
	 * @param {Mixed} err2
	 */
	Users.onError = new Q.Event(function (err, err2) {
		console.warn(Q.firstErrorMessage(err, err2));
	}, 'Users.onError');

	/**
	 * This event is fired when a device has been registered for a logged-in user.
	 * @event onDevice
	 * @param {Object} device See Users_Device
	 */
	Users.onDevice = new Q.Event(function (response) {
		console.log("Device registered for user with id " + Users.loggedInUserId());
	}, 'Users.onError');

	Users.init = {};

	/**
	 * Initialize Web3
	 * Ensures that this is done only once
	 * @method init.web3
	 * @param {Function} callback Called after Web3 init completed
	 * @param {Object} options
	 *   @param {String} [options.appId=Q.info.app] Only needed if you have multiple apps on platform
	 */
	Users.init.web3 = function (callback, options) {
		if (Q.getObject("init.web3.complete", Users)) {
			callback && callback();
		}

		if (!Q.getObject('web3', Users.apps)) {
			return;
		}

		var scriptsToLoad = [
			'{{Users}}/js/web3/ethers-5.2.umd.min.js',
			'{{Users}}/js/web3/evm-chains.min.js',
			'{{Users}}/js/web3/ethereumProvider.2.10.1.min.js' //'https://unpkg.com/@walletconnect/ethereum-provider'
		];

		Q.addScript(scriptsToLoad, function () {
			Users.init.web3.complete = true;

			if (Users.Web3.walletConnectProvider
			|| Q.getObject("ethereum.request", window)
			|| Q.isEmpty(Q.Users.apps.web3)) {
				return callback && callback(null);
			}
			var projectId = null;
			for (var appId in Q.Users.apps.web3) {
				if (appId !== '*') {
					projectId = Q.getObject([appId, 'providers', 'walletconnect', 'projectId'], Q.Users.apps.web3);
					break;
				}
			}
			if (!projectId) {
				return callback && callback("Users.init.web3: Missing Q.Users.apps.web3." + Users.communityId + ".providers.walletconnect.projectId");
			}

			var optionalChains = [];
			var rpcMap = {};
			if (typeof Users.Web3.chains === "object") {
				for (var chainId in Users.Web3.chains) {
					var c = Web3.chains[chainId];
					var r = c.rpcUrls;
					optionalChains.push(parseInt(chainId));
					rpcMap[chainId] = Q.isArrayLike(r) ? r[0]: 0;
				};
			}
			window['@walletconnect/ethereum-provider'].EthereumProvider.init({
				projectId: projectId, // REQUIRED your projectId
				showQrModal: true, // REQUIRED set to "true" to use @walletconnect/modal
				qrModalOptions: { themeMode: "light" },
				optionalChains: optionalChains,
				rpcMap: rpcMap,
				methods: ["eth_sendTransaction", "personal_sign", "eth_sign", "wallet_switchEthereumChain", "wallet_addEthereumChain"],
				//optionalMethods: ["eth_accounts","eth_requestAccounts","eth_sendRawTransaction","eth_sign","eth_signTransaction","eth_signTypedData","eth_signTypedData_v3","eth_signTypedData_v4","wallet_switchEthereumChain","wallet_addEthereumChain","wallet_getPermissions","wallet_requestPermissions","wallet_registerOnboarding","wallet_watchAsset","wallet_scanQRCode"],
				events: ["chainChanged", "accountsChanged","disconnect","connect"],
				optionalEvents: ["message"],
				metadata: {
					name: Q.info.app,
					description: 'Web3 Client',
					url: Q.info.baseUrl,
					icons: [Q.url("{{baseUrl}}/img/icon/icon.png")]
				},
			}).then(function (walletConnectProvider) {
				Users.Web3.walletConnectProvider = walletConnectProvider;
				callback && callback();
			});
		}, options);
	};

	Users.init.web3 = Q.getter(Users.init.web3);

	/**
	 * Check whether string is community id
	 * @method isCommunityId
	 * @static
	 * @param {String} id
	 * @return {boolean}
	 */
	Users.isCommunityId = function (id) {
		if (!id || id[0] !== id[0].toUpperCase()) {
			return false;
		}

		return true;
	};
	
	/**
	 * Check if an icon is custom or whether it's been automatically generated
	 * @method isCustomIcon
	 * @static
	 * @param {String} icon
	 * @param {Boolean} [unlessImported=false] - If true, don't treat imported icon as custom
	 * @return {boolean}
	 */
	Users.isCustomIcon = function (icon, unlessImported=false) {
		if (!icon) {
			return false;
		}
		return !!((!unlessImported && icon.indexOf('imported') >= 0)
		|| icon.match(/\/icon\/[0-9]+/)
		|| icon.indexOf('invited') >= 0);
	};

    Users.authenticate = new Q.Method();
        
	Users.getPlatformAppId = function (platform, appId) {
		return Q.getObject([platform, appId, 'appIdForAuth'], Users.apps)
			|| Q.getObject([platform, '*', 'appIdForAuth'], Users.apps)
			|| Q.getObject([platform, appId, 'appId'], Users.apps);
	};
	
	priv.handleXid = function _handleXid(platform, platformAppId, xid, onSuccess, onCancel, options) {
		var ignoreXid = Q.cookie('Users_ignorePlatformXids_'+platform+"_"+platformAppId);

		// the following line prevents multiple prompts for the same user,
		// which can be a problem especially if the authenticate() is called
		// multiple times on the same page, or because the page is reloaded
		Q.cookie('Users_ignorePlatformXids_'+platform+"_"+platformAppId, xid);

		var key = platform + "_" + platformAppId;
		if (Users.loggedInUser && Users.loggedInUser.xids[key] == xid) {
			// The correct user is already logged in.
			// Call onSuccess but do not pass a user object -- the user didn't change.
			priv._doSuccess(null, platform, platformAppId, onSuccess, onCancel, options);
			return;
		}
		if (options.prompt === undefined || options.prompt === null) {
			// show prompt only if we aren't ignoring this platform xid
			// and not actively trying to log in
			if (xid == ignoreXid && !Users.login.interacting) {
				// for example, we're just doing login with tryQuietly or Users.authenticate
				priv._doCancel(null, platform, platformAppId, onSuccess, onCancel, options);
			} else {
				Users.prompt(platform, xid, __doAuthenticate, __doCancel);
			}
		} else if (options.prompt === false) {
			// authenticate without prompting
			__doAuthenticate();
		} else if (options.prompt === true) {
			// show the usual prompt no matter what
			Users.prompt(platform, xid, __doAuthenticate, __doCancel);
		} else if (typeof options.prompt === 'function') {
			// custom prompt
			options.prompt(platform, xid, __doAuthenticate, __doCancel);
		} else {
			Users.authenticate.occurring = false;
			throw new Q.Error("Users.authenticate: options.prompt is the wrong type");
		}
		
		function __doCancel(x) {
			priv._doCancel.call(this, platform, platformAppId, x, onSuccess, onCancel, options);
		}

		function __doAuthenticate() {
			var adapter = Users.adapters[platform];
			if (!adapter) {
				throw new Q.Error("Unknown auth platform: " + platform);
			}

			var fields = adapter.buildAuthFields(options);

			priv._doAuthenticate(
				fields,
				platform,
				platformAppId,
				onSuccess,
				onCancel,
				options
			);
		}

		function __doAuthenticate() {
			var adapter = Users.authenticate[platform];
			var fields = {};
			if (adapter && typeof adapter.buildAuthFields === 'function') {
				fields = adapter.buildAuthFields(
					platform,
					platformAppId,
					onSuccess,
					onCancel,
					options
				);
				if (!fields) {
					return; // adapter already canceled
				}
			} else if (Q.Users.authPayload[platform]) {
				Q.extend(fields, Q.Users.authPayload[platform]);
				fields.dontUpdateXid = !!Q.getObject("dontUpdateXid", options);
			}
			priv._doAuthenticate(
				fields,
				platform,
				platformAppId,
				onSuccess,
				onCancel,
				options
			);
		}
	}
	
	priv._doSuccess = function _doSuccess(user, platform, platformAppId, onSuccess, onCancel, options) {
		// if the user hasn't changed then user is null here
		Users.connected[platform] = true;
		Users.onConnected.handle.call(Users, platform, user, options);
		Q.handle(onSuccess, this, [user, options]);
		Users.authenticate.occurring = false;
	}

	priv._doCancel = function _doCancel(platform, platformAppId, xid, onSuccess, onCancel, options) {
		if (xid) {
			// NOTE: the following line makes us ignore this xid
			// until the user explicitly wants to connect.
			// This usually has the right effect -- because the user
			// doesn't want to see the prompt all the time.
			// However, sometimes if the user is already logged in
			// and then the javascript discovers that the platform connection was lost,
			// the user will not be prompted to restore it when it becomes available again.
			// They will have to do it explicitly (calling Users.authenticate with prompt: true)
			Q.cookie('Users_ignorePlatformXids_'+platform+"_"+platformAppId, xid);
		}
		delete Users.connected[platform];
		Users.onDisconnected.handle.call(Users, platform, options);
		Q.handle(onCancel, Users, [options]);
		Users.authenticate.occurring = false;
	}
	
	priv._doAuthenticate = function _doAuthenticate(fields, platform, platformAppId, onSuccess, onCancel, options) {
		Q.req('Users/authenticate', 'data', function (err, response) {
			var fem = Q.firstErrorMessage(err, response);
			if (fem) {
				alert(fem);
				return priv._doCancel(platform, platformAppId, fields.xid, onSuccess, onCancel, options);
			}
			Q.Response.processScriptDataAndLines(response);
			var user = response.slots.data;
			if (user.authenticated !== true) {
				priv.result = user.authenticated;
			}
			priv.used = platform;
			user.result = user.authenticated;
			user.used = platform;
			Users.loggedInUser = new Users.User(user);
			Q.nonce = Q.cookie('Q_nonce') || Q.nonce;
			priv._doSuccess(user, platform, platformAppId, onSuccess, onCancel, options);
		}, {
			method: "post",
			loadExtras: "session",
			fields: Q.extend({ platform: platform, appId: platformAppId }, fields)
		});
	}

	Q.request.options.beforeRequest.push(
	function (url, slotNames, options, callback) {
		var fields = options.fields ? Q.copy(options.fields) : {};
		var found = false;
		Q.each(Users.requireLogin, function (u, v) {
			if (url.split('?')[0] != u) {
				return;
			}
			var nonce = Date.now();
			fields[(Users.signatures || {}).nonceField || 'Q_Users_nonce'] = nonce;
			found = true;
			var fieldNames = Q.isArrayLike(v) ? v : Object.keys(fields);
			Users.sign(fields, function (err, fields) {
				options.fields = fields;
				callback(url, slotNames, options);
			}, fieldNames);
		});
		if (!found) {
			return callback(url, slotNames, options);
		}
	});

	/**
	 * Generates a signature for a specific payload with the user's private key, if it has been saved in IndexedDB.
	 * Gets canonical serialization of the payload with Q.serialize(),
	 * then gets the key from IndexedDB and signs the serialization.
	 * It can be verified with Users.verify() in JS or Q_Users::verify() in PHP.
	 * @method signature
	 * @static
	 * @param {Object} payload The payload to sign. It will be serialized with Q.serialize()
	 * @param {Function} callback Receives err and then the signature, if one was computed, followed by the keypair
	 * @param {Object} options
	 * @param {Object} [options.key] Set the key to use, to sign the payload with
	 * @param {Array} [options.fieldNames] The names of the fields from the payload to sign, otherwise signs all.
	 * @return {Boolean} Returns true unless crypt.subtle is undefined because the page is in insecure context
	 */
	Users.signature = function (payload, callback, options) {
		if (!crypto || !crypto.subtle) {
			Q.handle(callback, null, ["Users.signature: insecure context, crypto.subtle unavailable"]);
			return false;
		}
		var fieldNames = options && options.fieldNames;
		// if (fieldNames && fieldNames.indexOf(Users.signatures.nonceField) < 0) {
		// 	fieldNames.push(Users.signatures.nonceField);
		// }
		var serialized = Q.serialize(
			fieldNames ? Q.take(payload, fieldNames) : payload
		);
		var key = (options && options.key) || Users.Session.key.loaded;
		if (key) {
			_sign(null, key);
		} else {
			Users.Session.getKey(_sign);
		}
		function _sign(err, key) {
			if (!key) {
				return Q.handle(callback, null, ["Users.signature: key not found"]);
			}
			crypto.subtle.sign(
				{
					name: 'ECDSA',
					hash: 'SHA-256'
				}, 
				key.privateKey,
				new TextEncoder().encode(serialized)
			).then(function (arrayBuffer) {
				var signature = Array.prototype.slice.call(
					new Uint8Array(arrayBuffer), 0
				).toHex();
				Q.handle(callback, null, [null, signature, key]);
			}).catch(function (e) {
				Q.handle(callback, null, [e]);
			});
		}
	};

	Users.prompt = new Q.Method({
		options: {
			dialogContainer: 'body'
		}
	});
	Users.scope = new Q.Method();
	Users.sign = new Q.Method();
	Users.bridgeResolve = new Q.Method();

	Users.login = new Q.Method({
		options: {
			onCancel: new Q.Event(),
			onSuccess: new Q.Event(function Users_login_onSuccess(user, options, priv) {
				// default implementation
				if (Q.isEmpty(user)) {
					return;
				}

				// the user changed, redirect to their home page
				var urls = Q.info.urls || {};
				var nextUrl = options.successUrl;
				if (priv.result === 'register' && options.onboardingUrl) {
					nextUrl = options.onboardingUrl;
				}
				var url = nextUrl || urls[Q.info.app + '/home'] || Q.url('');
				Q.handle(options.onComplete, Q.Users, [user, options, priv]);
				if (!options.ignoreRedirect) {
					Q.handle(url);
				}				
			}, 'Users'),
			onResult: new Q.Event(function Users_login_onResult(user, options, priv) {
				Q.Dialogs.close(Q.Users.login.dialog);
			}),
			onActivated: new Q.Event(),
			onRequireComplete: new Q.Event(),
			onComplete: new Q.Event(),
			onDialog: new Q.Event(),
			onboardingUrl: null,
			successUrl: null,
			accountStatusURL: null,
			tryQuietly: false,
			using: 'native', // can also be a platform name like 'facebook'
			scope: ['email'], // the permissions to ask for
			linkToken: null,
			dialogContainer: 'body',
			setupRegisterForm: null,
			identifierType: 'email,mobile',
			activation: 'activation'
		}
	});
	/**
	 * Platform plugins register their login handler here.
	 * Key is the platform name (e.g. "facebook"), value is a function(options, authenticate, onCancel).
	 * @property {Object} login.handlers
	 */
	Users.login.handlers = {};

	/**
	 * State shared with platform plugins whose methods take part in logging in
	 * @property {Object} priv
	 * @private
	 */
	Users.priv = priv;

	Users.onComplete = new Q.Event();

	/**
	 * Logs out the current user.
	 * @method logout
	 * @static
	 */
	Users.logout = function () { } // temporarily

	/**
	 * A shorthand way to get the id of the logged-in user, if any
	 * @method loggedInUserId
	 * @static
	 * @return {String} the id of the logged-in user, or the empty string if not logged in
	 */
	Users.loggedInUserId = function () {
		return Users.loggedInUser ? Users.loggedInUser.id : '';
	};

	/**
	 * Users batch getter.
	 * @method get
	 * @param {String} userId The user's id
	 * @param {Function} callback
	 *    if there were errors, first parameter is an array of errors
	 *  otherwise, first parameter is null and second parameter is a Users.User object
	 */
	Users.get = function (userId, callback) {
		var func = Users.batchFunction(Q.baseUrl({
			userIds: userId
		}), 'user', ['userIds']);
		func.call(this, userId, function Users_get_response_handler(err, data) {
			var msg = Q.firstErrorMessage(err, data);
			if (!msg && !data.user) {
				msg = "Users.get: no such user";
			}
			if (msg) {
				Users.onError.handle.call(this, msg, err, data.user);
				Users.get.onError.handle.call(this, msg, err, data.user);
				return callback && callback.call(this, msg);
			}
			var user = new Users.User(data.user);
			callback.call(user, err, user);
		});
	}
	Users.get.onError = new Q.Event();

	/**
	 * Calculate the url of a user's icon
	 * @method iconUrl
	 * @static
	 * @param {String} icon the value of the user's "icon" field
 	 * @param {String|Number|false} [size=40] The last part after the slash, such as "50.png" or "50".
	 *  Setting it to false skips appending "/size".
 	 *  Setting it to "largestWidth"or "largestHeight" gets the size with largest explicit width or height, respectively.
	 * @return {String} the url
	 */
	Users.iconUrl = function Users_iconUrl(icon, size) {
		if (!icon) {
			console.warn("Users.iconUrl: icon is empty");
			return '';
		}
		if ((size === true) // for backward compatibility
		|| (!size && size !== false)) {
			size = '40';
		}
		if (size === 'largestWidth' || size === 'largestHeight') {
			size = Q.largestSize(Q.image.sizes['Users/icon'], size === 'largestHeight');
		}
		// todo: if userId, then use the default:
		// web/Q/uploads/Users/cel/wlr/cr/icon/imported
		size = (String(size).indexOf('.') >= 0) ? size : size + '.png';
		var src = Q.interpolateUrl(icon + (size ? '/' + size : ''));
		return src.isUrl() || icon.substring(0, 2) === '{{'
			? Q.url(src)
			: Q.url('{{Users}}/img/icons/' + src);
	};

	/**
	 * Constructs a user from fields, which are typically returned from the server.
	 * @class User
	 * @constructor
	 * @param {String} fields
	 */
	var User = Users.User = function (fields) {
		Q.extend(this, fields);
		this.xids = this.xids || {};
		this.typename = 'Q.Users.User';
	};

	/**
	 * Calculate the url of a user's icon
	 * @method iconUrl
	 * @param {String|Number|false} [size=40] The last part after the slash, such as "50.png" or "50".
	 *  Setting it to false skips appending "/size".
	 *  Setting it to "largestWidth"or "largestHeight" gets the size with largest explicit width or height, respectively.
	 * @return {String} the url
	 */
	Users.User.prototype.iconUrl = function Users_User_iconUrl(size) {
		var icon = this.icon;
		if (this.id) {
			icon = icon.interpolate({
				userId: this.id.splitId()
			});
		}
		return Users.iconUrl(icon, size);
	};

	Users.User.get = Users.get.bind(Users);

	function _constructUser(fields) {
		var user = new Users.User(fields);

		// update the Users.get cache
		Users.get.cache.removeEach(fields.id);
		if (fields.id) {
			Users.get.cache.set(
				[fields.id], 0,
				user, [null, user]
			);
		}
	}

	Users.batchFunction = function Users_batchFunction(baseUrl, action, fields) {
		return Q.batcher.factory(
			Users.batchFunction.functions, baseUrl,
			"/action.php/Users/" + action, "batch", "batch",
			{
				preprocess: function (args) {
					var i, j, obj = {}, field;
					for (i = 0; i < args.length; ++i) {
						for (j = 0; j < fields.length; ++j) {
							field = fields[j];
							obj[field] = obj[field] || [];
							obj[field].push(args[i][j]);
						}
					}
					return obj;
				}
			}
		);
	};
	Users.batchFunction.functions = {};

	Q.onActivate.set(function (elem) {
		$(elem || document)
		.off('click.Users', 'a')
		.on('click.Users', 'a', function (e) {
			var href = $(this).attr('href');
			if (!Users.requireLogin || !Users.requireLogin[href]) {
				return;
			}
			var platform = Users.requireLogin[href];
			if (platform === true) {
				platform = null;
			}
			if (platform && !Users.connected[platform]) {
				Users.login({
					'using': platform,
					onSuccess: href
				});
				e.preventDefault();
			} else if (!platform) {
				Users.login({
					onSuccess: href
				});
				e.preventDefault();
			}
		});
	}, 'Users');

	Users.importContacts = function (platform) {
		window.open(Q.action("Users/importContacts?platform=" + platform), "import_contacts", "scrollbars,resizable,width=700,height=500");
	};

	Users.setIdentifier = new Q.Method({
		options: {
			onCancel: null,
			onSuccess: null, // gets passed session
			identifierType: 'email,mobile',
			dialogContainer: 'body'
		}
	});

	priv._submitting = false;
	Users.submitClosestForm = function submitClosestForm() {
		priv._submitting = true;
		$(this).closest('form').submit();
		setTimeout(function () {
			priv._submitting = false;
		}, 500);
		return false;
	}

	Users.vote = new Q.Method();

	/**
	 * Places a hint to click or tap on the screen
	 * @static
	 * @method hint
	 * @param {String} key A key to ensure the hint appears only the first time for each user. Check Users.hinted to see if this has happened.
	 * @param {Element|Object|Array} elementsOrPoints Indicates where to display the hint. A point should contain properties "x" and "y". Can also be an array of elements or points.
	 * @param {String} [options.src] the url of the hint pointer image
	 * @param {Point} [options.hotspot={x:0.5,y:0.3}] "x" and "y" represent the location of the hotspot within the image, using fractions between 0 and 1
	 * @param {String} [options.width="200px"]
	 * @param {String} [options.height="200px"]
	 * @param {Integer} [options.zIndex=99999]
	 * @param {Boolean|Object} [options.waitUntilVisible=false] Wait until it's visible, then show hint right away. You can also pass an options here for Q.Pointer.waitUntilVisible(). Typically used together with dontStopBeforeShown.
	 * @param {boolean} [option.dontStopBeforeShown=false] Don't var Q.Pointer.stopHints stop this hint before it's shown. If waitUntilVisible is true, the stopHints checks are deferred.
	 * @param {Boolean} [options.dontRemove=false] Pass true to keep current hints displayed
	 * @param {String} [options.audio.src] Can be used to play an audio file.
	 * @param {String} [options.audio.from=0] Number of seconds inside the audio to start playing the audio from. Make sure audio is longer than this.
	 * @param {String} [options.audio.until] Number of seconds inside the audio to play the audio until. Make sure audio is longer than this.
	 * @param {String} [options.audio.removeAfterPlaying] Whether to remove the audio object after playing
	 * @param {Integer} [options.show.delay=500] How long to wait after the function call (or after audio file has loaded and starts playing, if one was specified) before showing the hint animation
	 * @param {Integer} [options.show.initialScale=10] The initial scale of the hint pointer image in the show animation
	 * @param {Integer} [options.show.duration=500] The duration of the hint show animation
	 * @param {Function} [options.show.ease=Q.Animation.ease.smooth]
	 * @param {Integer} [options.hide.duration=500] The duration of the hint hide animation
	 * @param {Function} [options.hide.ease=Q.Animation.ease.smooth]
	 */
	Users.hint = function (key, elementOrPoint, options) {
		if (!elementOrPoint || !Users.loggedInUser || Users.hinted.indexOf(key) >= 0) {
			return false;
		}
		Q.Pointer.hint(elementOrPoint, options);
		Users.hinted.push(key);
		Users.vote('Users/hinted', key);
		return true;
	};
	
	/**
	 * Shows the next hint for an event
	 * @static
	 * @method nextHint
	 * @param {String} eventName Pass the name of an event, previously set with
	 *  Q.Users.addHint(), and the function will show the next unshown hint for that event.
	 * @return {Boolean} whether a hint was shown or not
	 */
	Users.nextHint = function (eventName) {
		var key, info, index, targets, options;
		info = Users.nextHint.hints[eventName];
		if (!info || !Q.isArrayLike(info)) {
			return false;
		}
		Q.each(info, function (hintIndex) {
			var k = [eventName, hintIndex].join('/');
			if (Users.hinted.indexOf(k) < 0) {
				index = hintIndex;
				key = k;
				return false;
			}
		});
		if (!key) {
			return false; // all hints have been shown
		}
		targets = info[index][0];
		options = info[index][1];
		Users.hint(key, targets, options);
		return true;
	};
	
	Users.nextHint.hints = {};
	
	/**
	 * Adds the hint information for use with Q.Users.nextHint() function.
	 * @static
	 * @method setHint
	 * @param {String} eventName Pass the name of an event, previously set with
	 *  Q.Users.setHint(), and the function will show the next unshown hint for that event.
	 * @param {Element|Object|String|Array} targets see Q.Pointer.hint()
	 * @param {Object} [options] see Q.Pointer.hint()
	 * @param {Number} [hintHindex] You can specify this to override an existing hint,
	 *  otherwise it just adds this hint as the next in the queue.
	 */
	Users.addHint = function (eventName, targets, options, hintIndex) {
		var h = Users.nextHint.hints[eventName] = Users.nextHint.hints[eventName] || [];
		if (hintIndex >= 0) {
			h[hintIndex] = [targets, options];
		} else {
			h.push([targets, options]);
		}
	};

	Users.getContacts = new Q.Method();

	Users.getLabels = new Q.Method();
    
    Users.getPermissions = new Q.Method();
    
    Users.managePermissions = new Q.Method();

	/**
	 * Request storage access from the browser. Must be called from within
	 * a user gesture (click handler). On grant, the iframe gains access to
	 * unpartitioned first-party cookies for the current origin and should be
	 * reloaded to pick them up. Cross-browser: Safari (iOS/macOS) and
	 * Chrome (desktop/Android) both implement the Storage Access API.
	 *
	 * @method requestStorageAccess
	 * @static
	 * @param {Function} callback Receives (err, granted)
	 */
	Users.requestStorageAccess = function (callback) {
		if (!document.requestStorageAccess) {
			return callback && callback(new Error('not supported'));
		}
		var checkHas = document.hasStorageAccess
			? document.hasStorageAccess()
			: Promise.resolve(false);
		checkHas.then(function (has) {
			if (has) return callback && callback(null, true);
			return document.requestStorageAccess().then(function () {
				callback && callback(null, true);
			}, function (err) {
				callback && callback(err || new Error('denied'), false);
			});
		}, function (err) {
			callback && callback(err, false);
		});
	};

	/**
	 * Methods for setting up common user interface elements
	 * @class Users.Interface
	 */
	Users.Interface = {
		/**
		 * Set up cover photo editor
		 * @method coverPhoto
		 * @static
		 * @param {Element} trigger the button
		 * @param {Element} container 
		 * @param {Object} options
		 */
		coverPhoto: function (trigger, container, options) {
			var userId = Q.Users.loggedInUserId();
			if (!userId) {
				return false;
			}
			var splitId = userId.splitId('');
			var url = Q.url("{{baseUrl}}/Q/uploads/Users/" + splitId + "/cover/" + Q.image.defaultSize['Users/cover'] + ".png?" + new Date().getTime());
			container.style['background-image'] = "url(" + url + ")";
			Q.Tool.setUpElement(trigger, 'Q/imagepicker', Q.extend({
				saveSizeName: 'Users/cover',
				//showSize: state.icon || $img.width(),
				path: 'Q/uploads/Users',
				subpath: splitId + '/cover',
				save: "Users/cover",
				onSuccess: function () {
					var newUrl = Q.url("{{baseUrl}}/Q/uploads/Users/" + splitId + "/cover/" + Q.image.defaultSize['Users/cover'] + ".png?" + new Date().getTime());
					container.style['background-image'] = "url(" + newUrl + ")";
				}
			}, options));
			Q.activate(trigger);
		}
	};

	/**
	 * Methods for user sessions
	 * @class Users.Session
	 */
	Users.Session = Q.Method.define({
		key: {
			generateOnLogin: true,
			name: 'ECDSA', 
			namedCurve: 'P-256',
			hash: 'SHA-256'
		},
		getKey: new Q.Method(),
		generateKey: new Q.Method(),
		clearKey: new Q.Method(),
		recover: new Q.Method()
	}, "{{Users}}/js/methods/Users/Session",
	function() {
		return [Users, priv];
	});

	/**
	 * WebAuthn / passkey ceremonies. All verification happens server-side; this
	 * drives navigator.credentials and ferries base64url-encoded bytes to and
	 * from the Users/webauthn handler.
	 * @class Users.WebAuthn
	 */
	Users.WebAuthn = {
		/**
		 * Whether this browser supports WebAuthn.
		 * @method supported
		 * @return {Boolean}
		 */
		supported: function () {
			return !!(window.PublicKeyCredential && navigator.credentials
				&& navigator.credentials.create && navigator.credentials.get);
		},
		_fromB64url: function (s) {
			s = String(s).replace(/-/g, '+').replace(/_/g, '/');
			while (s.length % 4) { s += '='; }
			var bin = atob(s), buf = new Uint8Array(bin.length);
			for (var i = 0; i < bin.length; ++i) { buf[i] = bin.charCodeAt(i); }
			return buf.buffer;
		},
		_toB64url: function (buf) {
			var bytes = new Uint8Array(buf), bin = '';
			for (var i = 0; i < bytes.length; ++i) { bin += String.fromCharCode(bytes[i]); }
			return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
		},
		_options: function (fields, callback) {
			Q.req('Users/webauthn', ['options'], function (err, res) {
				var fem = Q.firstErrorMessage(err, res);
				if (fem) { return callback(fem); }
				callback(null, res.slots.options);
			}, { method: 'get', fields: fields });
		},
		/**
		 * Create and register a new passkey for the logged-in user.
		 * @method register
		 * @param {Object} [options] { purpose, nickname }
		 * @param {Function} callback receives (err, slots)
		 */
		register: function (options, callback) {
			if (typeof options === 'function') { callback = options; options = {}; }
			options = options || {};
			var WA = this;
			if (!WA.supported()) { return callback('WebAuthn is not supported in this browser'); }
			WA._options({ register: 1, purpose: options.purpose || 'login' }, function (err, opts) {
				if (err) { return callback(err); }
				var pub = Q.copy(opts);
				pub.challenge = WA._fromB64url(opts.challenge);
				pub.user = Q.extend({}, opts.user);
				pub.user.id = WA._fromB64url(opts.user.id);
				pub.excludeCredentials = (opts.excludeCredentials || []).map(function (c) {
					return { type: c.type, id: WA._fromB64url(c.id) };
				});
				navigator.credentials.create({ publicKey: pub }).then(function (cred) {
					var r = cred.response;
					var payload = {
						id: cred.id,
						rawId: WA._toB64url(cred.rawId),
						type: cred.type,
						response: {
							clientDataJSON: WA._toB64url(r.clientDataJSON),
							attestationObject: WA._toB64url(r.attestationObject),
							transports: r.getTransports ? r.getTransports() : []
						}
					};
					Q.req('Users/webauthn', ['registered', 'credentialId'], function (err2, res2) {
						var fem = Q.firstErrorMessage(err2, res2);
						if (fem) { return callback(fem); }
						callback(null, res2.slots);
					}, {
						method: 'post',
						fields: { register: 1, response: payload, nickname: options.nickname || '' }
					});
				}).catch(function (e) { callback((e && e.message) || 'passkey creation was cancelled'); });
			});
		},
		/**
		 * Authenticate with a passkey. With the default "login" purpose the user
		 * is logged in; with "step_up" (and a token) it completes a pending
		 * sensitive-action intent.
		 * @method authenticate
		 * @param {Object} [options] { purpose, token }
		 * @param {Function} callback receives (err, slots)
		 */
		authenticate: function (options, callback) {
			if (typeof options === 'function') { callback = options; options = {}; }
			options = options || {};
			var WA = this, purpose = options.purpose || 'login';
			if (!WA.supported()) { return callback('WebAuthn is not supported in this browser'); }
			WA._options({ purpose: purpose }, function (err, opts) {
				if (err) { return callback(err); }
				var pub = Q.copy(opts);
				pub.challenge = WA._fromB64url(opts.challenge);
				pub.allowCredentials = (opts.allowCredentials || []).map(function (c) {
					return { type: c.type, id: WA._fromB64url(c.id) };
				});
				navigator.credentials.get({ publicKey: pub }).then(function (cred) {
					var r = cred.response;
					var ext = cred.getClientExtensionResults ? cred.getClientExtensionResults() : {};
					var payload = {
						id: cred.id,
						rawId: WA._toB64url(cred.rawId),
						type: cred.type,
						response: {
							clientDataJSON: WA._toB64url(r.clientDataJSON),
							authenticatorData: WA._toB64url(r.authenticatorData),
							signature: WA._toB64url(r.signature),
							userHandle: r.userHandle ? WA._toB64url(r.userHandle) : null
						}
					};
					var slots = (purpose === 'step_up') ? ['stepUp', 'userId'] : ['loggedIn', 'userId'];
					Q.req('Users/webauthn', slots, function (err2, res2) {
						var fem = Q.firstErrorMessage(err2, res2);
						if (fem) { return callback(fem); }
						if (res2.slots.userId) { Q.nonce = Q.cookie('Q_nonce') || Q.nonce; }
						// extensionResults carry PRF/largeBlob output for the
						// client-side key layer; they are never sent to the server
						callback(null, Q.extend({}, res2.slots, { extensionResults: ext, credentialId: cred.id }));
					}, {
						method: 'post',
						loadExtras: 'session',
						fields: Q.extend({ response: payload, purpose: purpose },
							options.token ? { token: options.token } : {})
					});
				}).catch(function (e) { callback((e && e.message) || 'passkey request was cancelled'); });
			});
		},
		/**
		 * Satisfy a pending sensitive-action intent with a user-verified passkey.
		 * @method stepUp
		 * @param {String} token the pending intent token
		 * @param {Function} callback receives (err, slots)
		 */
		stepUp: function (token, callback) {
			this.authenticate({ purpose: 'step_up', token: token }, callback);
		},
		/**
		 * Client-side key layer. A per-user data-encryption key (DEK) is wrapped
		 * by a secret the client derives, in this order of preference:
		 * PRF output from the authenticator, a largeBlob, a device key in
		 * IndexedDB, or a password. The server stores only the wrapped key and
		 * the PRF salt -- never the secret or the DEK.
		 * @class Users.WebAuthn.secret
		 */
		secret: {
			/**
			 * Derive a wrapping key (CryptoKey, AES-GCM) from the strongest
			 * mechanism available for a just-completed assertion.
			 * @method deriveWrappingKey
			 * @param {Object} assertion the slots object from authenticate()
			 * @param {Object} [options] { password } for the password fallback
			 * @return {Promise} resolves to { key: CryptoKey, mechanism: String }
			 */
			deriveWrappingKey: function (assertion, options) {
				options = options || {};
				var ext = (assertion && assertion.extensionResults) || {};
				var subtle = window.crypto && window.crypto.subtle;
				if (!subtle) { return Promise.reject('WebCrypto not available'); }
				var self = this;
				// 1. PRF
				var prf = ext.prf && ext.prf.results && ext.prf.results.first;
				if (prf) {
					return self._importAes(prf).then(function (k) {
						return { key: k, mechanism: 'prf' };
					});
				}
				// 2. largeBlob (read)
				if (ext.largeBlob && ext.largeBlob.blob) {
					return self._importAes(ext.largeBlob.blob).then(function (k) {
						return { key: k, mechanism: 'largeBlob' };
					});
				}
				// 3. device key in IndexedDB
				return self._deviceKey().then(function (k) {
					if (k) { return { key: k, mechanism: 'indexeddb' }; }
					// 4. password
					if (options.password) {
						return self._fromPassword(options.password).then(function (pk) {
							return { key: pk, mechanism: 'password' };
						});
					}
					return Promise.reject('no key-derivation mechanism available');
				});
			},
			_importAes: function (buf) {
				return window.crypto.subtle.importKey('raw',
					buf.byteLength === 32 ? buf : buf.slice(0, 32),
					{ name: 'AES-GCM' }, false, ['wrapKey', 'unwrapKey', 'encrypt', 'decrypt']);
			},
			_fromPassword: function (password) {
				var enc = new TextEncoder();
				var subtle = window.crypto.subtle;
				return subtle.importKey('raw', enc.encode(password), 'PBKDF2', false, ['deriveKey'])
					.then(function (base) {
						return subtle.deriveKey({
							name: 'PBKDF2',
							salt: enc.encode('Users/webauthn/pwsalt'),
							iterations: 310000, hash: 'SHA-256'
						}, base, { name: 'AES-GCM', length: 256 }, false,
						['wrapKey', 'unwrapKey', 'encrypt', 'decrypt']);
					});
			},
			_deviceKey: function () {
				// get-or-create a non-extractable AES key stored in IndexedDB
				return new Promise(function (resolve) {
					if (!window.indexedDB) { return resolve(null); }
					var open = indexedDB.open('Users.WebAuthn', 1);
					open.onupgradeneeded = function () { open.result.createObjectStore('keys'); };
					open.onerror = function () { resolve(null); };
					open.onsuccess = function () {
						var db = open.result;
						var tx = db.transaction('keys', 'readonly');
						var g = tx.objectStore('keys').get('deviceKey');
						g.onsuccess = function () {
							if (g.result) { return resolve(g.result); }
							window.crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 },
								false, ['wrapKey', 'unwrapKey', 'encrypt', 'decrypt'])
							.then(function (k) {
								var tx2 = db.transaction('keys', 'readwrite');
								tx2.objectStore('keys').put(k, 'deviceKey');
								tx2.oncomplete = function () { resolve(k); };
								tx2.onerror = function () { resolve(k); };
							});
						};
						g.onerror = function () { resolve(null); };
					};
				});
			},
			/**
			 * Generate a fresh per-user DEK, wrap it with the derived key, and
			 * store the wrapped bytes on the credential.
			 * @method enroll
			 * @param {String} credentialId
			 * @param {Object} assertion the slots object from authenticate()
			 * @param {Object} [options] { password }
			 * @param {Function} callback (err, { mechanism })
			 */
			enroll: function (credentialId, assertion, options, callback) {
				if (typeof options === 'function') { callback = options; options = {}; }
				var self = this;
				var subtle = window.crypto.subtle;
				self.deriveWrappingKey(assertion, options).then(function (w) {
					return subtle.generateKey({ name: 'AES-GCM', length: 256 }, true,
						['encrypt', 'decrypt']).then(function (dek) {
						var iv = window.crypto.getRandomValues(new Uint8Array(12));
						return subtle.wrapKey('raw', dek, w.key, { name: 'AES-GCM', iv: iv })
							.then(function (wrapped) {
								var out = new Uint8Array(12 + wrapped.byteLength);
								out.set(iv, 0); out.set(new Uint8Array(wrapped), 12);
								return { wrapped: Users.WebAuthn._toB64url(out.buffer), mechanism: w.mechanism };
							});
					});
				}).then(function (res) {
					Q.req('Users/webauthn', ['enrolled'], function (err, data) {
						var fem = Q.firstErrorMessage(err, data);
						if (fem) { return callback(fem); }
						callback(null, data.slots.enrolled);
					}, {
						method: 'put',
						fields: { credentialId: credentialId, wrappedKey: res.wrapped, mechanism: res.mechanism }
					});
				}).catch(function (e) { callback((e && e.message) || String(e)); });
			},
			/**
			 * Fetch the wrapped key for a credential and unwrap it to the DEK.
			 * @method restore
			 * @param {String} credentialId
			 * @param {Object} assertion the slots object from authenticate()
			 * @param {Object} [options] { password }
			 * @param {Function} callback (err, CryptoKey)
			 */
			restore: function (credentialId, assertion, options, callback) {
				if (typeof options === 'function') { callback = options; options = {}; }
				var self = this;
				var subtle = window.crypto.subtle;
				Q.req('Users/webauthn', ['secret'], function (err, data) {
					var fem = Q.firstErrorMessage(err, data);
					if (fem) { return callback(fem); }
					var bundle = data.slots.secret;
					if (!bundle.wrappedKey) { return callback('no wrapped key enrolled'); }
					self.deriveWrappingKey(assertion, options).then(function (w) {
						var raw = new Uint8Array(Users.WebAuthn._fromB64url(bundle.wrappedKey));
						var iv = raw.slice(0, 12), body = raw.slice(12);
						return subtle.unwrapKey('raw', body, w.key, { name: 'AES-GCM', iv: iv },
							{ name: 'AES-GCM' }, true, ['encrypt', 'decrypt']);
					}).then(function (dek) {
						callback(null, dek);
					}).catch(function (e) { callback((e && e.message) || String(e)); });
				}, { method: 'get', fields: { secret: 1, credentialId: credentialId } });
			}
		}
	};

	/**
	 * Methods for user intents
	 * @class Users.Intent
	 */
	Users.Intent = Q.Method.define({
		actions: {},
		provision: new Q.Method(),
		start: new Q.Method(),
		mint: new Q.Method(),
		onStarted: Q.Event.factory({}, [""]),
		onProvisioned: Q.Event.factory({}, [""]),
		onCompleted: Q.Event.factory({}, [""])
	}, "{{Users}}/js/methods/Users/Intent",
	function() {
		return [Users, priv];
	});
	
	/**
	 * OAuth 2.0 helpers
	 * @class Users.OAuth
	 */
	Users.OAuth = {
		/**
		 * The callback URL the platform redirects back to. Points at the
		 * generic Users/oauth handler. Registered in each platform's portal.
		 */
		redirectUri: Q.url('Users/oauth'),

		/**
		 * Builds a platform authorize URL on the client (for flows that do not
		 * go through the intent-driven server handler). The server-driven flow
		 * in Users.OAuth.start() builds its own URL and ignores this.
		 * @method url
		 * @param {String} authorizeUri e.g. "https://twitter.com/i/oauth2/authorize"
		 * @param {String} client_id
		 * @param {String|Array} [scope] space-joined if an array
		 * @param {Object} [options]
		 *   @param {String} [options.redirectUri=Users.OAuth.redirectUri]
		 *   @param {String} [options.responseType="code"]
		 *   @param {String} [options.state]
		 * @return {String}
		 */
		url: function (authorizeUri, client_id, scope, options) {
			options = options || {};
			var params = {
				response_type: options.responseType || 'code',
				client_id: client_id,
				redirect_uri: options.redirectUri || Users.OAuth.redirectUri,
				scope: Q.isArrayLike(scope) ? Array.prototype.join.call(scope, ' ') : (scope || ''),
				state: options.state || Math.random().toString(36).slice(2)
			};
			var parts = [];
			for (var k in params) {
				parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(params[k]));
			}
			return authorizeUri
				+ (authorizeUri.indexOf('?') >= 0 ? '&' : '?')
				+ parts.join('&');
		},

		/**
		 * Runs an OAuth 2.0 flow over the Users.Intent system (popup + status).
		 * Body in {{Users}}/js/methods/Users/OAuth/start.js
		 * @method start
		 */
		start: new Q.Method()
	};

	Q.Method.define(
		Users.OAuth,
		'{{Users}}/js/methods/Users/OAuth',
		function () { return [Users, priv]; }
	);

	priv._Users_manage = function(action, method, fields, field, Constructor, getter, callback) {
		if (getter) {
			getter.cache.clear();
		}
		Q.req(action, field, function _Users_manage_response_handler(err, data) {
			var msg = Q.firstErrorMessage(err, data);
			if (msg) {
				Users.onError.handle.call(this, msg, err, data);
				Users.get.onError.handle.call(this, msg, err, data);
				return callback && callback.call(this, msg);
			}
			var obj = field && data.slots[field] ? new Constructor(data.slots[field]) : null;
			Q.handle(callback, obj, [err, obj]);
		}, {
			method: method,
			fields: fields
		});
	}
	
	/**
	 * Constructs a contact from fields, which are typically returned from the server.
	 * @class Users.Contact
	 * @constructor
	 * @param {Object} fields
	 */
	var Contact = Users.Contact = function Users_Contact(fields) {
		Q.extend(this, fields);
		this.typename = 'Q.Users.Contact';
	};
	Contact.get = new Q.Method();
	Contact.add = new Q.Method();
	Contact.remove = new Q.Method();
	Q.Method.define(Contact,
		"{{Users}}/js/methods/Users/Contact", 
		function() {
			return [Users, priv];
		}
	);

	/**
	 * Constructs a label from fields, which are typically returned from the server.
	 * @class Users.Label
	 * @constructor
	 * @param {Object} fields
	 */
	var Label = Users.Label = function Users_Label(fields) {
		Q.extend(this, fields);
		this.typename = 'Q.Users.Label';
	};
	var Lp = Label.prototype;
	/**
	 * Calculate the url of a label's icon
	 * @method
	 * @param {Number|false} [size=40] The last part after the slash, such as "50.png" or "50". Setting it to false skips appending "/size"
	 * @return {String} the url
	 */
	Lp.iconUrl = function Users_Label_iconUrl(size) {
		return Users.iconUrl(this.icon.interpolate({
			userId: this.userId.splitId()
		}), size);
	};

	Label.isExternal = function (label) {
		return label.startsWith(Label.externalPrefix);
	};

	Label.labelTitle = function (label) {
		return Q.getObject([label, 'title'], Q.Users.labels)
			|| label.split('/').pop().toCapitalized();
	};

	Label.get = new Q.Method();
	Label.add = new Q.Method();
	Label.update = new Q.Method();
	Label.remove = new Q.Method();

	Q.Method.define(Label,
		"{{Users}}/js/methods/Users/Label", 
		function() {
			return [Users, priv];
		}
	);

	Q.Text.addFor(
		['Q.Tool.define', 'Q.Template.set'],
		'Users/', ["Users/content"]
	);
	Q.Tool.define({
		"Users/avatar": "{{Users}}/js/tools/avatar.js",
		"Users/list": {
			js: "{{Users}}/js/tools/list.js",
			css: "{{Users}}/css/tools/list.css"
		},
		"Users/pile": {
			js: "{{Users}}/js/tools/pile.js",
			css: "{{Users}}/css/tools/pile.css"
		},
		"Users/labels": {
			js: "{{Users}}/js/tools/labels.js",
			css: ["{{Users}}/css/tools/labels.css"],
            text: ["Users/content","Users/labels"]
		},
		"Users/roles": {
			js: "{{Users}}/js/tools/roles.js",
			css: "{{Users}}/css/tools/roles.css"
		},
		"Users/contacts": {
			js: "{{Users}}/js/tools/contacts.js",
			css: "{{Users}}/css/tools/contacts.css"
		},
		"Users/status": "{{Users}}/js/tools/status.js",
		"Users/friendSelector": "{{Users}}/js/tools/friendSelector.js",
		"Users/getintouch": "{{Users}}/js/tools/getintouch.js",
		"Users/sessions": "{{Users}}/js/tools/sessions.js",
		"Users/language": "{{Users}}/js/tools/language.js",
		"Users/people": {
			js: "{{Users}}/js/tools/people.js",
			css: "{{Users}}/css/tools/people.css"
		},
		"Users/web3/address": {
			js: "{{Users}}/js/tools/web3/address.js",
			css: "{{Users}}/css/tools/web3/address.css"
		},
		"Users/web3/community": {
			js: "{{Users}}/js/tools/web3/community.js",
			css: ["{{Users}}/css/tools/web3/community.css"], // "{{Q}}/css/bootstrap-custom/bootstrap.css"
            text: ["Users/content", "Users/web3/community"]
		}
	});

	Q.beforeInit.add(function _Users_beforeInit() {

		Q.Users.cacheWhere = Q.getObject("cache.where", Users) || 'document';

		var preferredLanguage = Q.getObject("loggedInUser.preferredLanguage", Q.Users);
		if (preferredLanguage && Q.getObject('login.serverOptions.setLanguage', Q.Users)) {
			Q.Text.setLanguage.apply(Q.Text, [preferredLanguage]);
		}

		if (Q.Frames) {
			Users.get = Q.Frames.useMainFrame(Users.get, 'Q.Users.get');
		}
		Users.get = Q.getter(Users.get, {
			cache: Q.Cache[Users.cacheWhere]("Users.get", 100),
			throttle: 'Users.get',
			prepare: function (subject, params, callback) {
				if (subject instanceof User) {
					return callback(subject, params);
				}
				if (params[0]) {
					return callback(subject, params);
				}
				var user = params[1] = new User(subject);
				return callback(user, params);
			}
		});
		
		Users.lastSeenNonce = Q.cookie('Q_nonce');

		Users.logout = new Q.Method({
			options: {
				url: Q.action('Users/logout'),
				using: '*',
				onSuccess: new Q.Event(function (loggedOutOf, options) {
					var urls = Q.urls || {};
					Q.handle(Q.getObject("welcomeUrl", options)
						|| urls[Q.info.app + '/welcome']
						|| Q.url(''));
				}, 'Users')
			}
		}, 0);
		// define methods for Users to replace method stubs
		Q.Method.define(
			Users, 
			'{{Users}}/js/methods/Users', 
			function() {
				return [Users, priv];
			}
		);

		Q.extend(Users.login.options, Users.login.serverOptions);
		Q.extend(Users.logout.options, Users.logout.serverOptions);
		Q.extend(Users.setIdentifier.options, Users.setIdentifier.serverOptions);
		Q.extend(Users.prompt.options, Users.prompt.serverOptions);

	}, 'Users');

	Q.Socket.connect.validateAuth = function (ns, url, options) {
		if (!options.auth || !options.auth.capability) {
			return false;
		}
		var c = typeof options.auth.capability === 'string'
			? JSON.parse(options.auth.capability)
			: options.auth.capability;
		if (Q.isEmpty(c.permissions)) {
			return false;
		}
		return true;
	};

	Q.onInit.add(function () {
		// Maintain backward-compatible behavior
		var permissions = Q.getObject('capability.permissions', Users) || [];
		var found = false;
		if (Q.info.socket && Q.info.socket.permissions) {
			for (var i=0; i<permissions.length; ++i) {
				if (Q.info.socket.permissions.indexOf(permissions[i]) >= 0) {
					found = true;
					break;
				}
			}
		}
		if (found) {
			// the capability enables socket connectivity
			Q.setObject('Q.Socket.connect.options.auth.capability',
				JSON.stringify(Users.capability));
		}
		priv._register_localStorageKey = "Q.Users.register.success " + Q.info.baseUrl;

		Q.Text.get('Users/content', function (err, text) {
			if (text) Q.extend(Q.text.Users, 10, text);
		});

		if (Users.loggedInUser && Q.typeOf(Users.loggedInUser) !== 'Q.Users.User') {
			Users.loggedInUser = new Users.User(Users.loggedInUser);
			Q.nonce = Q.cookie('Q_nonce') || Q.nonce;
		}

		// Initialize per-platform handlers
		var appId = Q.info.app;
		for (var platform in Users.apps) {
			var platformAppId = Users.getPlatformAppId(platform, appId);
			// an app can set loadWhenNeeded to keep a platform's libraries off
			// every page, and have them load when the user first logs in with it
			if (platformAppId
			&& !Q.getObject([platform, appId, 'loadWhenNeeded'], Users.apps)) {
				Q.handle(Users.init[platform]);
			}
		}
		Users.OAuth.redirectUri = Q.action('Users/oauthed');

		var prefix = Q.getObject('Q.info.sessionIdPrefixes.authenticated');
		var nonce = Q.cookie('Q_nonce');
		if (prefix && nonce && nonce.startsWith(prefix) && !Q.Users.loggedInUser) {
			_fetchUserData();
		}
		Q.request.options.onProcessed.set(_fetchUserData, 'Users');

		// --- IFRAME AWARENESS AND MESSAGE HANDLING ---

		var inIframe = (window.self !== window.top);
		var expectedParentOrigin = Q.getObject('Q.info.expectedParentOrigin') || null;

		// Q.Users.Embed.call dispatcher — handles postMessage RPC from parent.
		// Registered unconditionally in iframe context, regardless of session key state.
		if (inIframe) {
			window.addEventListener('message', function (ev) {
				if (expectedParentOrigin && ev.origin !== expectedParentOrigin) return;
				var data = ev.data || {};
				if (data.type !== 'Q.Users.Embed.call') return;
				if (!data.id || !data.method) return;

				var handlers = Q.getObject('Q.Users.Embed.handlers') || {};
				var handler = Q.getObject(data.method, handlers);

				function respond(err, result) {
					var targetOrigin = expectedParentOrigin || '*';
					try {
						window.parent.postMessage({
							type: 'Q.Users.Embed.return',
							id: data.id,
							error: err ? (err.message || String(err)) : null,
							result: result
						}, targetOrigin);
					} catch (e) {
						Q.warn('Users: Q.Users.Embed.return postMessage failed: ' + e);
					}
				}

				if (!handler) {
					respond(new Error('no handler for method: ' + data.method));
					return;
				}

				try {
					handler(data.params || {}, respond);
				} catch (e) {
					respond(e);
				}
			}, false);
		}

		// Session key recovery flow — only matters if we don't already have a key
		Q.ServiceWorker.onActive.addOnce(function () {
			if (!Users.Session.publicKey && Users.Session.key.generateOnLogin) {
				Users.Session.getKey(function (err, key) {
					if (key) return; // key already exists

					var tmt = null;
					var handled = false;

					function _hydrateAndRecover(recoveryKey) {
						if (handled) return;
						handled = true;
						if (tmt) clearTimeout(tmt);
						var storeName = 'Q.Users.keys';
						Q.IndexedDB.open(Q.info.baseUrl, storeName, 'id', function (err, db) {
							if (err || !db) {
								Q.warn('Users: cannot open IndexedDB to hydrate recovery key: ' + err);
								Users.Session.generateKey();
								return;
							}
							Q.IndexedDB.put(db, storeName, 'Users.Recovery', recoveryKey, function (err2) {
								if (err2) {
									Q.warn('Users: failed to store hydrated recovery key: ' + err2);
									Users.Session.generateKey();
									return;
								}
								Users.Session.recover();
							});
						});
					}

					window.addEventListener('message', function (ev) {
						if (expectedParentOrigin && ev.origin !== expectedParentOrigin) {
							Q.warn('Users: rejected postMessage from unexpected origin: ' + ev.origin);
							return;
						}
						var data = ev.data || {};
						if (!data.type) return;

						if (data.type === 'Q.Users.recoveryKey.recover'
						 || data.type === 'Q.Users.recoveryKey.restored') {
							Q.log('Users: received ' + data.type + ' from parent');
							var key = data.payload && data.payload.recoveryKey;
							if (key) {
								_hydrateAndRecover(key);
							}
						}
					}, false);

					var waitMs = expectedParentOrigin ? 3000 : 300;
					tmt = setTimeout(function () {
						if (handled) return;
						handled = true;
						Q.log('Users: no recoveryKey response from parent within ' + waitMs + 'ms, generating fresh');
						Users.Session.generateKey();
					}, waitMs);

					if (inIframe) {
						try {
							var targetOrigin = expectedParentOrigin || '*';
							window.parent.postMessage(
								{ type: 'Q.Users.recoveryKey.request' },
								targetOrigin
							);
							Q.log('Users: requested recovery key from parent');
						} catch (e) {
							Q.warn('Users: postMessage request to parent failed: ' + e);
						}
					} else {
						if (tmt) clearTimeout(tmt);
						Users.Session.generateKey();
					}
				});
			}
		});

		// Register handlers for parent-side Q.Users.Embed.call invocations.
		// Inline because the handler is tiny; if more handlers are added,
		// refactor to Users.Embed.handlers via Q.Method.define.
		Q.setObject('Q.Users.Embed.handlers.Users.bridge.mint',
		function (params, respond) {
			Users.Intent.mint('Users/bridge', 'web', Q.info.app, function (err, token) {
				if (err) return respond(err);
				respond(null, token);
			});
		});

		// Remove cookie jar in (partitioned) top-level context
		if (window.self === window.top) {
			try { sessionStorage.removeItem('Q.cookieJar'); } catch (e) {}
		}

	}, 'Users');
	
	$('body').on('click', '[data-users-login]', function () {
		Q.Users.login({
			successUrl: location.href
		});
		return false;
	});

	Q.Page.onActivate('').add(function _Users_Q_Page_onActivate_handler() {
		if (Users.loggedInUser) {
			Users.loggedInUser = new Users.User(Users.loggedInUser);
		}
		$.fn.plugin.load('Q/placeholders');
		$('#notices_set_email, #notices_set_mobile')
			.on(Q.Pointer.fastclick, function () {
				Q.plugins.Users.setIdentifier();
				return false;
			});

		document.documentElement.removeClass(Users.loggedInUser ? 'Users_loggedOut' : 'Users_loggedIn');
		document.documentElement.addClass(Users.loggedInUser ? 'Users_loggedIn' : 'Users_loggedOut');

		var conflict = Q.getObject('Q.plugins.Users.bridgeConflict');
		if (!conflict || !conflict.token) return;
		if (Users.bridgeResolve.handled) return;
		Users.bridgeResolve.handled = true;
		Q.handle(Users.bridgeResolve, Users, [conflict]);
	}, 'Users');

	// handoff action
	Q.onHandleOpenUrl.set(function (url) {
		if (Q.getObject('cordova.plugins.browsertabs')) {
			cordova.plugins.browsertabs.close();
		}
		_setSessionFromQueryString(url.split('?')[1]);
	}, 'Users.handoff');

	Q.beforeActivate.add(function (elem) {
		// Every time before anything is activated,
		// process any preloaded users data we find
		Q.each(Users.User.preloaded, function (i, fields) {
			_constructUser(fields);
		});
		Users.preloaded = null;
	}, 'Users');

	function _fetchUserData(err, response) {
		Q.nonce = Q.cookie('Q_nonce') || Q.nonce;
		if (Users.lastSeenNonce 
		&& Users.lastSeenNonce !== Q.nonce
		&& !Users.login.occurring
		// && !Users.authenticate.occurring // events should happen during authenticating
		&& !Users.logout.occurring) {
			Q.nonce = Q.cookie('Q_nonce') || Q.nonce;
			Q.req("Users/login", 'data', function (err, res) {
				var liu = Users.loggedInUser;
				Q.Response.processScriptDataAndLines(res);
				Users.lastSeenNonce = Q.nonce = Q.cookie('Q_nonce') || Q.nonce;
				var msg = Q.firstErrorMessage(err, res && res.errors);
				if (msg) {
					return Users.onError.handle(msg, err);
				}
				Q.setObject('Q.Socket.connect.options.auth.capability', JSON.stringify(Users.capability));
				var user = res.slots.data.user;
				if (!user && liu) {
					Users.loggedInUser = null;
					Users.roles = {};
					Users.onLogout.handle();
				} else if (user && (!liu || user.id !== liu.id)) {
					Users.loggedInUser = new Users.User(user);
					Users.roles = res.slots.data.roles || {};
					Users.onLogin.handle(user);
				}
			}, {
				loadExtras: "session"
			});
		}
		Users.lastSeenNonce = Q.nonce;
		if (!response || !response.errors || !Q.Users.loggedInUser) {
			return;
		}
		var i, l = response.errors.length, lost = false;
		for (i = 0; i < l; ++i) {
			switch (response.errors[i].classname) {
				case 'Users_Exception_NotLoggedIn':
				case 'Q_Exception_NonceExpired':
					lost = true;
					break;
				default:
					break;
			}
		}
		if (lost) {
			Users.onLoginLost.handle();
			Users.loggedInUser = null;
			Users.Session.key.loaded = null;
			Users.roles = {};
			Q.Session.clear();
			Users.hinted = [];
		}
	}

	var ddc = document.documentElement;
	Users.onLogin = new Q.Event(function () {
		for (var role in Users.roles) {
			ddc.addClass('Users_role-' + Q.normalize(role).toCapitalized());
		}
		ddc.className = ddc.className.replace(' Users_loggedOut', '') + ' Users_loggedIn';

		// close all dialogs
		while (Q.Dialogs.dialogs.length) {
			Q.Dialogs.pop(true);
		}

		// set language
		var preferredLanguage = Q.getObject("loggedInUser.preferredLanguage", Users);
		var info = preferredLanguage ? [preferredLanguage] : Q.first(Q.info.languages);
		if (info) {
			Q.Text.setLanguage.apply(Q.Text, info);
		}
		if (Users.Session.key.generateOnLogin) {
			Users.Session.generateKey();
		}
		Q.Socket.recreateAll();
	}, 'Users');
	Users.onLogout = new Q.Event(function () {
		Users.Session.key.loaded = null;
		Users.Session.key.publicKey = null;
		Users.Session.clearKey();
		Users.loggedInUser = null;
		Users.roles = {};
		Users.hinted = [];
		Q.Session.clear();
		Users.authPayload.web3 = null;
		Web3.getContract.cache && Web3.getContract.cache.clear();
		ddc.className = ddc.className.replace(' Users_loggedIn', '') + ' Users_loggedOut';
		ddc.className = ddc.className.replace(/(Users_role-\w+s)+/g, '');
		var language = location.search.queryField('Q.language') || navigator.language;
		Q.Text.setLanguage.apply(Q.Text, language.split('-'));
		Q.Socket.disconnectAll();
		Q.Socket.reconnectAll(); // to trigger new onConnect
	}, 'Users');
	Users.onLoginLost = new Q.Event(function () {
		Users.Session.clearKey();
		Q.Socket.disconnectAll();
		Q.Socket.reconnectAll(); // to trigger new onConnect
		console.warn("Call to server was made which normally requires user login.");
	});
	Users.onConnected = new Q.Event();
	Users.onDisconnected = new Q.Event();

	/**
	 * Trying to grab contacts from device
	 * @class Users.chooseContacts
	 */
	Users.chooseContacts = function (callback) {
		// unified object of contacts
		var contacts = [];

		// method to get contacts for Cordova navigator.contacts plugin
		var _getCordovaContacts = function () {
			var contactOptions = new ContactFindOptions();
			contactOptions.filter = "";
			contactOptions.multiple = true;
			contactOptions.desiredFields = [
				navigator.contacts.fieldType.id,
				navigator.contacts.fieldType.displayName,
				navigator.contacts.fieldType.name,
				navigator.contacts.fieldType.phoneNumbers,
				navigator.contacts.fieldType.emails
			];
			var fields = [
				navigator.contacts.fieldType.displayName,
				navigator.contacts.fieldType.name
			];

			navigator.contacts.find(fields, function (data) {
				data = data.sort(function (a, b) {
					return (a.name.formatted > b.name.formatted) ? 1 : ((b.name.formatted > a.name.formatted) ? -1 : 0)
				});

				Q.each(data, function (i, obj) {
					obj.displayName = obj.displayName || obj.name.formatted;

					if (!obj.displayName) {
						return;
					}

					var exist = {};
					Q.each(obj.phoneNumbers, function (i, contact) {
						var value = contact.value.replace(/\D/g, '');

						if (exist[value]) {
							return obj.phoneNumbers.splice(i, 1);
						}
						exist[value] = 1;

						obj.phoneNumbers[i] = value;
					});

					Q.each(obj.emails, function (i, contact) {
						var value = contact.value;

						if (exist[value]) {
							return obj.emails.splice(i, 1);
						}
						exist[value] = 1;

						obj.emails[i] = value;
					});

					contacts.push(obj);
				});

				Q.handle(callback, contacts, ["cordova"]);
			}, function (err) {
				throw new Error("Users.chooseContacts._getCordovaContacts: " + err);
			}, contactOptions);
		};

		// method to get contacts for browser Picker Contacts API (if exists)
		function _getPickerContacts () {
            navigator.contacts.getProperties().then(function (supportedProperties) {
                navigator.contacts.select(supportedProperties, {multiple:true})
                    .then(function (results) {
                        Q.each(results, function (i, obj) {
                            obj.displayName = obj.name[0];

                            if (!obj.displayName) {
                                return;
                            }

                            obj.emails = Array.from(new Set(obj.email));
                            obj.icons = Array.from(new Set(obj.icon));

                            obj.phoneNumbers = Array.from(new Set(obj.tel));
                            obj.phoneNumbers = obj.phoneNumbers.map(function(e) {
                                return e.replace(/\D/g, '');
                            });

                            obj.id = obj.emails.join() + obj.phoneNumbers.join();

                            obj.emails = obj.emails.length ? obj.emails : null;
                            obj.phoneNumbers = obj.phoneNumbers.length ? obj.phoneNumbers : null;
                            obj.icons = obj.icons.length ? obj.icons : null;

                            contacts.push(obj);
                        });

                        Q.handle(callback, contacts, ["browser"]);
                    }).catch(function (ex) {
                    throw new Error("Users.chooseContacts._getPickerContacts: " + ex);
                });
            })
		};

		if (Q.info.isCordova) { // if cordova use navigator.contacts plugin
			_getCordovaContacts(callback);
		} else if ('contacts' in navigator && 'ContactsManager' in window) { // if Picker Contacts API available
			_getPickerContacts(callback);
		} else { // if none available
			Q.handle(callback, null);
		}
	};

	/**
	 * Operates with dialogs.
	 * @class Users.Dialogs
	 */
	Users.Dialogs = Q.Method.define({
		contacts: new Q.Method({
			options: {
				templateName: "Users/templates/contacts/dialog",
				filter: "Users/"
			}
		}),
		select: new Q.Method({
			options: {
				templateName: "Users/templates/contacts/select"
			}
		}),
		activate: new Q.Method()
	}, "{{Users}}/js/methods/Users/Dialogs", function() {
		return [Users, priv];
	});

	var Web3 = Users.Web3 = Q.Method.define({
		zeroAddress: '0x0000000000000000000000000000000000000000',
		chains: {},
		provider: null,
		web3Modal: null,

		connect: new Q.Method(),
		disconnect: new Q.Method(),
		login: new Q.Method(),
		loggedIn: new Q.Method(),	
		execute: new Q.Method(),
		getWalletAddress: new Q.Method(),
		getChainId: new Q.Method(),
		switchChain: new Q.Method(),
		withChain: new Q.Method(),
		getContract: new Q.Method(),
		getFactory: new Q.Method(),
		transaction: new Q.Method(),

		onAccountsChanged: new Q.Event(),
		onChainChanged: new Q.Event(),
		onConnect: new Q.Event(),
		onDisconnect: new Q.Event(),
		onAccounts: new Q.Event(),
		onSign: new Q.Event(),

		toChecksumAddress(address) {
			return ethers.utils.getAddress(address)
		},

		/**
		 * Converts a hex value into a decimal string.
		 *
		 * Behavior:
		 * - If digits is undefined, trim trailing zeros
		 * - If digits is provided, fixed number of fractional digits
		 *
		 * @method toDecimal
		 * @param {String} hex
		 * @param {Number} [decimals=18]
		 * @param {Number} [digits] Optional fixed fractional digits
		 * @return {String|null}
		 */
		toDecimal: function (hex, decimals, digits) {
			decimals = (decimals !== undefined) ? decimals : 18;

			if (!hex) return null;

			try {
				let value = BigInt(hex);
				let base = 10n ** BigInt(decimals);

				let integer = value / base;
				let fraction = value % base;

				if (decimals === 0) {
					return integer.toString();
				}

				let fractionStr = fraction.toString().padStart(decimals, '0');

				if (digits !== undefined) {
					// fixed precision (truncate, not round)
					fractionStr = fractionStr.slice(0, digits).padEnd(digits, '0');
					return integer.toString() + '.' + fractionStr;
				}

				// default: trim trailing zeros
				fractionStr = fractionStr.replace(/0+$/, '');

				return fractionStr
					? integer.toString() + '.' + fractionStr
					: integer.toString();
			} catch (e) {
				return null;
			}
		},

		/**
		 * Converts a decimal string into hex.
		 *
		 * Behavior:
		 * - If bits is undefined, no padding, no masking
		 * - If bits is provided, modulo mask + left-pad to full width
		 *
		 * @method toHex
		 * @param {String|BigInt} input
		 * @param {Number} [decimals=18]
		 * @param {Number} [bits] Optional bit width (e.g. 160, 256)
		 * @return {String|null}
		 */
		toHex: function (input, decimals, bits) {
			decimals = (decimals !== undefined) ? decimals : 18;

			if (input === undefined || input === null) return null;

			try {
				if (typeof input === 'number') {
					throw new Error('Unsafe input: use string instead of Number');
				}

				let value;

				// Fast path for BigInt
				if (typeof input === 'bigint') {
					value = input;
				} else {
					let str = input.toString().trim();
					if (!str) return null;

					let negative = false;
					if (str[0] === '-') {
						negative = true;
						str = str.slice(1);
					}

					let [intPart, fracPart = ''] = str.split('.');
					intPart = intPart || '0';
					fracPart = fracPart.padEnd(decimals, '0').slice(0, decimals);

					let base = 10n ** BigInt(decimals);

					value =
						BigInt(intPart) * base +
						BigInt(fracPart || '0');

					if (negative) {
						value = -value;
					}
				}

				// Apply modulo only if bits specified
				if (bits !== undefined) {
					let mod = 1n << BigInt(bits);
					value = ((value % mod) + mod) % mod;
				}

				let hex = value.toString(16);

				// Pad only if bits specified
				if (bits !== undefined) {
					let byteLength = Math.ceil(bits / 8);
					let hexLength = byteLength * 2;
					hex = hex.padStart(hexLength, '0');
				}

				return '0x' + hex;
			} catch (e) {
				return null;
			}
		},
        
		/**
		 * Builds a block explorer link for a Web3 address or token path.
		 * @method getExplorerLink
		 * @static
		 * @param {String} address A string such as a token address or hash.
		 * @param {Number} chainId The chain id used to look up explorer URLs.
		 * @param {String} [partPrepend='token/'] Path prefix to insert before the address.
		 * @return {String|null} The explorer URL, the address itself if no explorer is configured, or null.
		 */
		getExplorerLink: function(address, chainId, partPrepend = 'token/') {
			if (!Q.Users.Web3.chains[chainId]) {
				return null;
			}
            if (Q.isEmpty(Q.Users.Web3.chains[chainId].blockExplorerUrls)) {
                return address;
            }
            var t = Q.Users.Web3.chains[chainId].blockExplorerUrls;
            t = Q.isArrayLike(t) ? t[0] : t;
			if (t.slice(-1) !== '/') {
				t += '/';
			}
            return t + partPrepend + address;
        },
		
		/**
		 * Abbreviates a Web3 address
		 * @param {String} address A string of the form "0x..."
		 * @param {Number} len The number of digits on either side of the ...""
		 * @return {String|null} Returns null if address is not valid
		 */
		abbreviateAddress: function (address, len) {
			len = len || 5;
			return Users.Web3.validate.address(address)
				? address.substring(0, 2+len) + '...' + address.substring(address.length-len)
				: null;
		},

		/**
		 * Synchronously get the currently selected address on current provider
		 * @method getSelectedXid
		 * @static
		 * @return {string} the currently selected address of the user in web3
		 */
		 getSelectedXid: function (provider) {
			var result;
			provider = provider || Web3.provider || window.ethereum;
			result = provider.selectedAddress || (provider.accounts && provider.accounts[0]);
			return result || null;
		},

		/**
		 * Synchronously get the logged-in user's ID on any chain
		 * @method getLoggedInUserXid
		 * @static
		 * @return {string} the currently selected address of the user in web3
		 */
		getLoggedInUserXid: function () {
			var xids = Q.getObject('Q.Users.loggedInUser.xids');
			var key = 'web3_all';
			return (xids && xids[key]) || false;
		},

		/**
		 * Get ethers.providers.JsonRpcBatchProvider(rpcUrl of chain)
		 * @param {string} chainId
		 * @return {ethers.providers.JsonRpcBatchProvider}
		 */
		getBatchProvider(chainId) {
			var url = Q.getObject([chainId, 'rpcUrls', 0], Web3.chains);
			if (!url) {
				throw new Q.Exception('Users.Web3.getContract: Web3.chains['+chainId+'].rpcUrls is empty');
			}
			return new ethers.providers.JsonRpcBatchProvider(url);
		},

		/**
		 * Parses a MetaMask / ethers error into a readable message or custom error string.
		 * @method parseMetamaskError
		 * @static
		 * @param {Object} err The error object returned from the wallet or RPC call.
		 * @param {Array} [contracts=[]] Contracts used to decode custom revert errors.
		 * @return {String} A human-readable error message.
		 */
		parseMetamaskError: function (err, contracts=[]) {
            if (err.code != '-32603' || Q.isEmpty(err.data)) {
				return err.message;
			}
			if (err.data.code != 3) {
				// handle "Internal JSON-RPC error."
				return (err.data.message);
			}
			//'execution reverted'
			var str = '';
			Q.each(contracts, function (i, contract) {
				try {
					var customErrorDescription = contract.interface.getError(
						ethers.utils.hexDataSlice(err.data.data, 0, 4)
					); // parsed
					if (customErrorDescription) {
						var decodedStr = ethers.utils.defaultAbiCoder.decode(
							customErrorDescription.inputs.map(function (obj) { return obj.type }),
							ethers.utils.hexDataSlice(err.data.data, 4)
						);
						str = customErrorDescription.name +'('
							+(decodedStr.length > 0 ? '"' + decodedStr.join('","') + '"' : '')
							+')';
						return false;
					}
				} catch (e) {}
			});
			if (Q.isEmpty(str)) {
				// handle: revert("here string message")
				return (err.data.message)
			}
			return (str);
        },
		validate: {
			notEmpty: function _validate_notEmpty(input) {
				return !Q.isEmpty(input);
			},
			integer: function _validate_integer(input) {
				return Q.isInteger(input)
			},
			numeric: function _validate_numeric(input) {
				return !isNaN(parseFloat(input)) && isFinite(input);
			},
			address: function _validate_address(address) {
				// here two ways: simple and custom;
				// since we have a ethers lib we will use it
				if (window.ethers) {
					return ethers.utils.isAddress(address);
				}
				
				//overwise
				// https://github.com/ethereum/go-ethereum/blob/aa9fff3e68b1def0a9a22009c233150bf9ba481f/jsre/ethereum_js.go#L2295-L2329
				if (!/^(0x)?[0-9a-f]{40}$/i.test(address)) {
					// check if it has the basic requirements of an address
					return false;
				} else if (/^(0x)?[0-9a-f]{40}$/.test(address) || /^(0x)?[0-9A-F]{40}$/.test(address)) {
					// If it's all small caps or all all caps, return true
					return true;
				} else {
					// Otherwise check each case
		            // var address = address.replace('0x','');
		            // var addressHash = Web3.utils.sha3(address.toLowerCase());
		            // for (var i = 0; i < 40; i++ ) {
		            //     // the nth letter should be uppercase if the nth digit of casemap is 1
		            //     if ((parseInt(addressHash[i], 16) > 7 && address[i].toUpperCase() !== address[i]) || (parseInt(addressHash[i], 16) <= 7 && address[i].toLowerCase() !== address[i])) {
		            //         return false;
		            //     }
		            // }
					return true;
				}
			}
		}
	}, "{{Users}}/js/methods/Users/Web3",
	function() {
		return [Users, priv];
	});

	Users.Communities = {
		Web3: {
			Contract: {
				adjustAbi: new Q.Method(),
				get: new Q.Method()
			},
			Roles: {
				prefixPattern: '<<< web3',
				labelPattern: new Q.Method(),
				isPatternCorrect: new Q.Method(),
				parsePattern: new Q.Method(),
				getAll: new Q.Method(),
				byUser: new Q.Method(),
				add: new Q.Method(),
				setRoleURI: new Q.Method(),
				manage: new Q.Method(),
				grantRole: new Q.Method(),
				revokeRole: new Q.Method(),
				getIndex: new Q.Method()
			}
		}
	};

	Users.Socket = {
		join: function (topicId, callback) {
			var s = Q.Socket.get('/Q');
			s && s.socket.emit('Users/Socket/join', topicId, callback);
		},
		leave: function (topicId, callback) {
			var s = Q.Socket.get('/Q');
			s && s.socket.emit('Users/Socket/leave', topicId, callback);
		}
	};

	/**
	 * Disconnect external platforms
	 */
	Users.disconnect = {};
	Users.disconnect.web3 = Web3.disconnect;

	Q.onReady.add(function () {
		var urls = Q.urls || {};
		Users.urls.onComplete = urls['Communities/home'];
		priv.subscribeToEvents(Users.Web3.provider);
	}, 'Users');

	priv.subscribeToEvents = function (provider) {
		if (!provider || !provider.on
		|| provider.subscribedToEvents) {
			return;
		}
		provider.on("accountsChanged", function (accounts) {
			accounts = accounts || [];
			Web3.getContract.cache && Web3.getContract.cache.clear();
			Web3.getFactory.cache && Web3.getFactory.cache.clear();
			Web3.onAccountsChanged.handle(accounts);
			if (!accounts.length) {
				Web3.onDisconnect.handle({ reason: "accounts empty" });
			}
		});
		provider.on("chainChanged", function (chainId) {
			Web3.onChainChanged.handle(chainId);
		});
		provider.on("connect", function (info) {
			Web3.onProviderConnect && Web3.onProviderConnect.handle(info);
		});
		provider.on("disconnect", function (error) {
			if (Users.logout.occurring || Web3.switchChainOccurring) {
				if (Web3.switchChainOccurring === true) {
					Web3.switchChainOccurring = false;
				}
				return;
			}
			Web3.onDisconnect.handle(error);
			Users.logout({ using: 'web3', url: '' });
		});
		provider.subscribedToEvents = true;
	}

	Q.Dialogs.push.options.onActivate.set(function (dialog, options) {
		if (!options || !options.apply) {
			return;
		}
		var $dialog = $(dialog);
		Users.hint("Users/dialogCloseHint", $dialog.find('.Q_close')[0], {
			show: {delay: 5000},
			dontStopBeforeShown: true,
			tooltip: {text: Q.text.Users.dialogs.Apply}
		});
	}, 'Users.dialogCloseHint');
	
	Users.cache = Users.cache || {};
	
	Q.ensure.loaders['Q.Users.Faces'] = '{{Users}}/js/Faces.js';
	Q.ensure.loaders['Q.Users.Eyes'] = '{{Users}}/js/Eyes.js';
	

})(Q, Q.jQuery);