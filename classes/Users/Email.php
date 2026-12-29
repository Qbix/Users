<?php
/**
 * @module Users
 */
/**
 * Class representing 'Email' rows in the 'Users' database
 * You can create an object of this class either to
 * access its non-static methods, or to actually
 * represent a email row in the Users database.
 *
 * @class Users_Email
 * @extends Base_Users_Email
 */
class Users_Email extends Base_Users_Email
{
	/**
	 * The setUp() method is called the first time
	 * an object of this class is constructed.
	 * @method setUp
	 */
	function setUp()
	{
		parent::setUp();
	}
	/**
	 * Send e-mail message
	 * @method sendMessage
	 * @param {string|array} $subject
	 *  The subject. May contain variable references to members of the $fields array.
	 *  You can also pass an array($source, array($key1, ...)) to use Q_Text to obtain
	 *  the subject.
	 * @param {string} $view
	 *  The name of a view for the body. Fields are passed to it.
	 * @param {array} $fields=array()
	 *  The fields referenced in the subject and/or view
	 * @param {array} [$options=array()] Array of options. Can include:
	 * @param {array} [$options.name] A human-readable name in addition to the address to send to.
	 * @param {array} [$options.from] An array of (emailAddress, humanReadableName)
	 * @param {array} [$options.delay] A delay, in milliseconds, to wait until sending email. Only works if Node server is listening.
	 * @param {string} [$options.language] Preferred language to be used for the view
	 * @param {array} [$options.html="Q/layout/email.php"] Preferred view file to use for HTML layout. Pass true to send HTML without a layout. Pass false for no HTML.
	 * @param {array} [$options.title] Optionally set a different title for an HTML email, otherwise subject is used.
	 * @param {array} [$options.head] Optionally any other text to insert into the HTML head, such as <style> tags etc.
	 * @throws Q_Exception_WrongType
	 * @return {bool} True if success or throw exception
	 */
	function sendMessage(
		$subject, 
		$view,
		$fields = array(),
		$options = array())
	{
		if (!Q_Valid::email($this->address, $emailAddress)) {
			throw new Q_Exception_WrongType(array(
				'field' => '$this->address',
				'type' => 'email address',
				'emailAddress' => $this->address
			));
		}
		
		if (!isset($options['html'])) {
			$options['html'] = Q_Config::get('Q', 'views', $view, 'html', 'Q/layout/email.php');
		}

		// set language if didn't defined yet
		if (!isset($options['language'])) {
			$options['language'] = Q::ifset($this, 'preferredLanguage', null);
		}

		if (is_array($subject)) {
			$source = $subject[0];
			$keys = $subject[1];
			$texts = Q_Text::get($source, array('language' => $options['language']));
			$tree = new Q_Tree($texts);
			$keyPath = implode('/', $keys);
			$args = array_merge($keys, array("Missing $keyPath in $source"));
			$subject = call_user_func_array(array($tree, 'get'), $args);
		}
		
		$app = Q::app();
		$subject = Q_Handlebars::renderSource($subject, $fields);
		$prevValue = Q_Html::$environmentWithoutJavascript;
		Q_Html::$environmentWithoutJavascript = true;
		try {
			$body = Q::view($view, $fields, array('language' => $options['language']));
			Q_Html::$environmentWithoutJavascript = $prevValue;
		} catch (Exception $e) {
			Q_Html::$environmentWithoutJavascript = $prevValue;
			throw $e;
		}

		$from = Q::ifset($options, 'from', Q_Config::get('Users', 'email', 'from', null));
		if (!isset($from)) {
			// deduce from base url
			$url_parts = parse_url(Q_Request::baseUrl());
			$domain = $url_parts['host'];
			$from = array("email@$domain", $domain);
		}
		if (!is_array($from)) {
			throw new Q_Exception_WrongType(array(
				'field' => '$options["from"]',
				'type' => 'array'
			));
		}
		
		/**
		 * @event Users/email/sendMessage {before}
		 * @param {string} subject
		 * @param {string} view
		 * @param {array} fields
		 * @param {array} options
		 * @return {boolean}
		 */
		$result = Q::event(
			'Users/email/sendMessage', 
			@compact('view', 'fields', 'options', 'subject', 'body', 'from'), 
			'before'
		);
		if (isset($result)) {
			return $result;
		}
		
		$sent = false;
		if (!empty($options['delay'])) {
			// Try to use Node.js to send the message
			$sent = Q_Utils::sendToNode(array(
				"Q/method" => "Users/sendMessage",
				"delay" => $options['delay'],
				"emailAddress" => $emailAddress,
				"subject" => $subject,
				"body" => $body,
				"options" => $options
			));
		}
		
		if (!$sent) {
			// Set up the default mail transport
			$smtp = Q_Config::get('Users', 'email', 'smtp', array('host' => 'sendmail'));
			$host = Q::ifset($smtp, 'host', null);
			if ($host === 'sendmail') {
				$transport = new Zend_Mail_Transport_Sendmail('-f'.reset($from));
			} else {
				if (is_array($smtp)) {
					$host = $smtp['host'];
					unset($smtp['host']);
				} else if (is_string($smtp)) {
					$host = $smtp;
					$smtp = array();
				}
				if (isset($host)) {
					$transport = new Zend_Mail_Transport_Smtp($host, $smtp);
				} else {
					$transport = null;
				}
			}

			if ($transport) {
				// UTF-8, so names and text in any language arrive as written (Zend_Mail defaults to ISO-8859-1)
				$email = new Zend_Mail('UTF-8');
				$email->setFrom(reset($from), next($from));
				if (isset($options['name'])) {
					$email->addTo($emailAddress, $options['name']);
				} else {
					$email->addTo($emailAddress);
				}
				$email->setSubject(mb_encode_mimeheader($subject, 'UTF-8', 'B'));

				// telemetry: identifies which app, host and code path sent this
				$tag = preg_replace('/[^A-Za-z0-9_-]/', '_', $view);
				$email->addHeader('X-Q-App', $app);
				$email->addHeader('X-Q-Host', gethostname());
				$email->addHeader('X-Q-View', $view);
				$email->addHeader('X-SES-MESSAGE-TAGS', "app=$app, view=$tag");
				if (empty($options['html'])) {
					$email->setBodyText($body);
				} else {
					if (is_string($options['html'])){
						$title = Q::interpolate(Q::ifset($options, 'title', $subject));
						$head = Q::ifset($options, 'head', Q_Config::get('Users', 'email', 'head', ''));
						$body = Q::view($options['html'], compact('body', 'title', 'head'));
					}
					$email->setBodyHtml($body);
				}
				/**
				 * @event Users/email/sendMessage/email {before}
				 * @param {string} subject
				 * @param {string} view
				 * @param {array} fields
				 * @param {array} options
				 * @param {Zend_Mail} email You can use this object's methods to add bcc and more.
				 * @return {boolean}
				 */
				$result = Q::event(
					'Users/email/sendMessage/email', 
					@compact('view', 'fields', 'options', 'subject', 'body', 'from', 'email'), 
					'before'
				);
				if (isset($result)) {
					return $result;
				}
				try {
					$email->send($transport);
				} catch (Exception $e) {
					throw new Users_Exception_EmailMessage(array('error' => $e->getMessage()));
				}
			} else {
				Q_Response::setNotice("Q/email", "Please set up SMTP in Users/email/smtp as in docs.", false);
			}
		}
		
		/**
		 * @event Users/email/sendMessage {after}
		 * @param {string} subject
		 * @param {string} view
		 * @param {array} fields
		 * @param {array} options
		 * @param {string} mail
		 * @param {mixed} transport
		 */
		Q::event(
			'Users/email/sendMessage', 
			@compact(
				'emailAddress', 'subject', 'body', 'view', 'fields', 
				'options', 'mail', 'app', 'transport'
			),
			'after'
		);
		return true;
	}
	
	function resendActivationMessage(
		$subject = null,
		$view = null,
		$fields = array(),
		$options = array())
	{
		if (!isset($subject)) {
			$subject = Q_Config::get('Users', 'transactional', 'resend', 'subject', Q_Config::get(
				'Users', 'transactional', 'activation', 'subject', 
				'Did you forget your passphrase?'
			));
		}
		if (!isset($view)) {
			$view = Q_Config::get('Users', 'transactional', 'resend', 'body', Q_Config::get(
				'Users', 'transactional', 'activation', 'body', 'Users/email/activation.php'
			));
		}
		$user = $this->get('user', null);
		if (!$user) {
			$user = new Users_User();
			$user->id = $this->userId;
			if (!$user->retrieve()) {
				throw new Users_Exception_NotVerified(array(
					'type' => 'email address'
				), 'emailAddress');
			}
		}
		$minutes = Q_Config::get('Users', 'activation', 'expires', 60*24*7);
		$this->activationCode = random_int(1000000, 9999999);
		$this->activationCodeExpires = new Db_Expression(
			"CURRENT_TIMESTAMP + INTERVAL $minutes MINUTE"
		);
		$this->authCode = sha1(microtime() . mt_rand());
		$link = Q_Uri::url('Users/activate?p=1&code='.urlencode($this->activationCode)
			. ' emailAddress='.urlencode($this->address));
		Users::$cache['Users/activate link'] = $link;
		$unsubscribe = Q_Uri::url('Users/unsubscribe?' . http_build_query(array(
			'authCode' =>  $this->authCode, 
			'emailAddress' => $this->address
		)));
		$communityName = Users::communityName();
		$communitySuffix = Users::communitySuffix();
		$email = $this;
		/**
		 * @event Users/resend {before}
		 * @param {Users_User} user
		 * @param {Users_Email} email
		 */
		Q::event('Users/resend', @compact('user', 'email', 'link', 'unsubscribe'), 'before');
		$this->save();
		$baseUrl = Q_Request::baseUrl();
		$fields2 = array_merge($fields, array(
			'user' => $user,
			'email' => $this,
			'app' => Q::app(),
			'communityName' => $communityName,
			'communitySuffix' => $communitySuffix,
			'baseUrl' => Q_Request::baseUrl(),
			'link' => $link,
			'code' => $this->activationCode,
			'domain' => parse_url($baseUrl, PHP_URL_HOST),
			'unsubscribe' => $unsubscribe
		));
		$this->sendMessage(
			$subject, 
			$view, 
			$fields2,
			$options
		); // may throw exception if badly configured
		/**
		 * @event Users/resend {after}
		 * @param {string} user
		 * @param {string} email
		 */
		Q::event('Users/resend', @compact('user', 'email'), 'after');
	}

	/**
	 * Patterns that mark the beginning of a quoted reply section.
	 * More specific patterns come first. Each is matched against a
	 * single trimmed line.
	 * @property $quotePatterns
	 * @type array
	 * @static
	 */
	static $quotePatterns = array(
		// Gmail: "On Mon, Dec 16, 2026 at 5:00 PM Name <email> wrote:"
		'/^On .{10,80} wrote:\s*$/',

		// Apple Mail: "On Dec 16, 2026, at 5:00 PM, Name <email> wrote:"
		'/^On .{10,80}, at .{3,20}, .{2,60} wrote:\s*$/',

		// Outlook block header — just the From: line; verified by _isOutlookHeader()
		'/^From:\s+.+/',

		// Outlook separator (row of underscores)
		'/^_{10,}\s*$/',

		// Zoho: "---- On Mon, 16 Dec 2026 ... wrote ----"
		'/^-{4,}\s*On .+ wrote\s*-{4,}\s*$/',

		// Yahoo: "On Monday, December 16, 2026, 05:00:00 PM EST, Name <email> wrote:"
		'/^On .{10,120},\s+.{2,60}\s+wrote:\s*$/',

		// Generic "wrote:" at end of line (catches most clients)
		'/wrote:\s*$/',

		// Forwarded message headers
		'/^-{2,}\s*Forwarded message\s*-{2,}\s*$/',
		'/^Begin forwarded message:\s*$/',

		// Original Message separator (some corporate clients)
		'/^-{3,}\s*Original Message\s*-{3,}\s*$/',
	);

	/**
	 * Patterns that mark a signature block.
	 * @property $signaturePatterns
	 * @type array
	 * @static
	 */
	static $signaturePatterns = array(
		// RFC 3676 signature delimiter: exactly "-- " followed by newline
		'/^-- $/',

		// Common variant: just dashes (2–5)
		'/^-{2,5}$/',

		// Mobile client footers
		'/^Sent from my (iPhone|iPad|Galaxy|Android|Samsung|Windows Phone|Huawei|Pixel|BlackBerry)/i',
		'/^Sent from (Yahoo Mail|Outlook|Mail) (for|on) (iOS|Android|Windows)/i',
		'/^Get Outlook for (iOS|Android)/i',
		'/^Sent from my (mobile device|phone|tablet)/i',
	);

	/**
	 * Strip quoted reply content from a plain-text email body,
	 * returning only the new text the sender wrote.
	 *
	 * Handles quoting styles from Gmail, Outlook, Apple Mail, Zoho,
	 * Yahoo, Thunderbird, and generic ">" quoting. Also strips
	 * signature blocks and mobile client footers.
	 *
	 * @method stripReply
	 * @static
	 * @param {string} $text Plain-text email body
	 * @return {string} The new reply content, trimmed
	 */
	static function stripReply($text)
	{
		if (!is_string($text) || !strlen(trim($text))) {
			return '';
		}

		// Normalize line endings
		$text = str_replace("\r\n", "\n", $text);
		$text = str_replace("\r", "\n", $text);

		$lines = explode("\n", $text);
		$result = array();
		$lineCount = count($lines);

		for ($i = 0; $i < $lineCount; $i++) {
			$line = $lines[$i];
			$trimmed = trim($line);

			// Check signature patterns
			if (self::_matchesAny($trimmed, self::$signaturePatterns)) {
				break;
			}

			// Check quote patterns
			if (self::_matchesAny($trimmed, self::$quotePatterns)) {
				// For the Outlook "From:" pattern, verify it really is
				// an Outlook header block by checking subsequent lines
				if (preg_match('/^From:\s+.+/', $trimmed)) {
					if (self::_isOutlookHeader($lines, $i)) {
						break;
					}
					// Not an Outlook header block — could be content
					// that happens to start with "From:"
					$result[] = $line;
					continue;
				}
				break;
			}

			// Lines starting with ">" — treat 3+ consecutive as a quote block
			if (preg_match('/^>/', $trimmed)) {
				$quotedRun = 0;
				for ($j = $i; $j < $lineCount; $j++) {
					if (preg_match('/^>/', trim($lines[$j]))) {
						$quotedRun++;
					} else {
						break;
					}
				}
				if ($quotedRun >= 3) {
					break;
				}
				// Fewer than 3 — might be intentional inline quoting
				$result[] = $line;
				continue;
			}

			$result[] = $line;
		}

		// Trim trailing blank lines
		while (!empty($result) && trim(end($result)) === '') {
			array_pop($result);
		}

		return trim(implode("\n", $result));
	}

	/**
	 * Strip reply content from an HTML email body.
	 * Converts blockquotes to ">" prefixed lines, strips tags,
	 * decodes entities, then delegates to stripReply().
	 *
	 * @method stripReplyHtml
	 * @static
	 * @param {string} $html HTML email body
	 * @return {string} Plain text of just the new reply
	 */
	static function stripReplyHtml($html)
	{
		if (!is_string($html) || !strlen(trim($html))) {
			return '';
		}

		// Convert <blockquote> elements to ">" prefixed lines
		$text = preg_replace_callback(
			'/<blockquote[^>]*>(.*?)<\/blockquote>/si',
			function ($matches) {
				$inner = strip_tags($matches[1]);
				$lines = explode("\n", $inner);
				return "\n" . implode("\n", array_map(function ($l) {
					return '> ' . $l;
				}, $lines)) . "\n";
			},
			$html
		);

		// Convert <br> and block-level closing tags to newlines
		$text = preg_replace('/<br\s*\/?>/i', "\n", $text);
		$text = preg_replace('/<\/(p|div|tr|li|h[1-6])>/i', "\n", $text);

		// Strip remaining HTML tags
		$text = strip_tags($text);

		// Decode HTML entities
		$text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		// Collapse excessive blank lines
		$text = preg_replace('/\n{3,}/', "\n\n", $text);

		return self::stripReply($text);
	}

	/**
	 * Parse a structured reply-to address to extract routing info.
	 * Addresses follow the pattern:
	 *   summary-{streamName}-{YYYY-MM-DD}@{domain}
	 *   outreach-{contactStreamName}@{domain}
	 *
	 * @method parseReplyAddress
	 * @static
	 * @param {string} $address The reply-to email address
	 * @return {array|null} Parsed components, or null if not routable.
	 *   Keys: type ('summary'|'outreach'), streamName, date (or null), domain
	 */
	static function parseReplyAddress($address)
	{
		if (!$address) {
			return null;
		}

		$parts = explode('@', $address);
		if (count($parts) !== 2) {
			return null;
		}

		$local = $parts[0];
		$domain = $parts[1];

		// summary-{streamName}-{YYYY-MM-DD}
		if (preg_match('/^summary-(.+)-(\d{4}-\d{2}-\d{2})$/', $local, $m)) {
			return array(
				'type'       => 'summary',
				'streamName' => $m[1],
				'date'       => $m[2],
				'domain'     => $domain
			);
		}

		// outreach-{contactStreamName}
		if (preg_match('/^outreach-(.+)$/', $local, $m)) {
			return array(
				'type'       => 'outreach',
				'streamName' => $m[1],
				'date'       => null,
				'domain'     => $domain
			);
		}

		return null;
	}

	/**
	 * Check whether a line matches any pattern in a list.
	 * @method _matchesAny
	 * @static
	 * @private
	 * @param {string} $line The trimmed line to test
	 * @param {array} $patterns Array of regex patterns
	 * @return {boolean}
	 */
	static function _matchesAny($line, $patterns)
	{
		foreach ($patterns as $pattern) {
			if (preg_match($pattern, $line)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Determine whether lines starting at $startIndex form an
	 * Outlook-style header block (From / Sent / To / Subject).
	 * @method _isOutlookHeader
	 * @static
	 * @private
	 * @param {array} $lines All lines of the email body
	 * @param {integer} $startIndex Index of the "From:" line
	 * @return {boolean}
	 */
	static function _isOutlookHeader($lines, $startIndex)
	{
		$headerFields = array('sent', 'to', 'subject', 'date', 'cc');
		$found = 0;
		$lineCount = count($lines);

		for ($i = $startIndex + 1; $i < min($startIndex + 6, $lineCount); $i++) {
			$trimmed = trim($lines[$i]);
			foreach ($headerFields as $field) {
				if (preg_match('/^' . preg_quote($field, '/') . ':\s+/i', $trimmed)) {
					$found++;
					break;
				}
			}
		}

		return $found >= 2;
	}

	/* * * */
	/**
	 * Implements the __set_state method, so it can work with
	 * with var_export and be re-imported successfully.
	 * @method __set_state
	 * @param {array} $array
	 * @return {Users_Email} Class instance
	 */
	static function __set_state(array $array) {
		$result = new Users_Email();
		foreach($array as $k => $v)
			$result->$k = $v;
		return $result;
	}
};
