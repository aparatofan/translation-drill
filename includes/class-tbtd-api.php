<?php
/**
 * Server-side client for the OpenAI Chat Completions API.
 *
 * The API key never leaves the server: the teacher page talks to this site's
 * REST API, and only this class talks to api.openai.com.
 *
 * Key and model fall back to TBT Swipe's settings when this plugin's own are
 * empty, so a site that already runs Swipe needs no second key.
 */

defined( 'ABSPATH' ) || exit;

class TBTD_API {

	const ENDPOINT      = 'https://api.openai.com/v1/chat/completions';
	const DEFAULT_MODEL = 'gpt-4o-mini';

	/** Swipe's option names, read only as a fallback. Never written. */
	const SWIPE_KEY_OPTION   = 'tbts_api_key';
	const SWIPE_MODEL_OPTION = 'tbts_model';

	/**
	 * Whether TBT → AI Keys (TBT Hub 1.7.0+) holds a key for Drill. When it
	 * does, every call goes through Hub; otherwise the old path runs.
	 *
	 * @return bool
	 */
	public static function uses_hub() {
		return class_exists( 'TBT_AI' ) && TBT_AI::has_key( 'drill' );
	}

	/**
	 * The key in use: this plugin's own, else Swipe's, else ''.
	 *
	 * @return string
	 */
	public static function api_key() {
		$own = (string) get_option( 'tbtd_api_key', '' );
		if ( '' !== $own ) {
			return $own;
		}
		return (string) get_option( self::SWIPE_KEY_OPTION, '' );
	}

	/**
	 * Where the key in use comes from: 'own', 'swipe' or ''.
	 *
	 * @return string
	 */
	public static function key_source() {
		if ( '' !== (string) get_option( 'tbtd_api_key', '' ) ) {
			return 'own';
		}
		return '' !== (string) get_option( self::SWIPE_KEY_OPTION, '' ) ? 'swipe' : '';
	}

	/**
	 * The model in use: this plugin's own setting, else Swipe's, else the default.
	 *
	 * @return string
	 */
	public static function model() {
		$own = trim( (string) get_option( 'tbtd_model', '' ) );
		if ( '' !== $own ) {
			return $own;
		}
		$swipe = trim( (string) get_option( self::SWIPE_MODEL_OPTION, '' ) );
		return '' !== $swipe ? $swipe : self::DEFAULT_MODEL;
	}

	/**
	 * Translate a batch of highlighted English sentences into Polish.
	 *
	 * @param string[] $en      English markup, one per sentence, already sanitised.
	 * @param string   $context Unused since 1.6.0 (callers pass ''); kept for safety.
	 * @return array|WP_Error List of ['pl','note','missing'] in input order.
	 */
	public static function translate( array $en, $context = '' ) {
		$text = self::chat( self::system_prompt(), self::user_prompt( $en, $context ), 8192 );
		if ( is_wp_error( $text ) ) {
			return $text;
		}

		$result = TBTD_Markup::parse_ai_items( $text, $en );

		if ( 'count' === $result ) {
			return new WP_Error(
				'tbtd_count_mismatch',
				__( 'The AI returned a different number of sentences than it was sent. Nothing was changed — please try again.', 'translation-drill' )
			);
		}
		if ( ! is_array( $result ) ) {
			return new WP_Error(
				'tbtd_parse_error',
				__( 'The AI answer could not be read. Nothing was changed — please try again.', 'translation-drill' )
			);
		}

		return $result;
	}

	/**
	 * Write new English sentences for the teacher to review. English only:
	 * the Polish still comes from translate(), after the teacher highlights.
	 *
	 * @param int      $count      Sentences wanted, already validated (3–10).
	 * @param string   $level      CEFR level, already validated.
	 * @param string   $vocabulary Vocabulary area, sanitised, or ''.
	 * @param string   $grammar    Grammar topic, sanitised, or ''.
	 * @param string[] $avoid      Plain English sentences already in the drill.
	 * @return string[]|WP_Error
	 */
	public static function generate( $count, $level, $vocabulary, $grammar, array $avoid ) {
		$count = (int) $count;
		$text  = self::chat(
			self::generate_system_prompt(),
			self::generate_user_prompt( $count, $level, $vocabulary, $grammar, $avoid ),
			2048
		);
		if ( is_wp_error( $text ) ) {
			return $text;
		}

		$result = TBTD_Markup::parse_ai_sentences( $text, $count );
		if ( ! is_array( $result ) ) {
			return new WP_Error(
				'tbtd_parse_error',
				__( 'The AI answer could not be read. Nothing was changed — please try again.', 'translation-drill' )
			);
		}

		return $result;
	}

	/**
	 * One Chat Completions call with a JSON-object answer.
	 *
	 * @param string $system     System prompt.
	 * @param string $user       User prompt.
	 * @param int    $max_tokens Completion token cap.
	 * @return string|WP_Error The message content.
	 */
	private static function chat( $system, $user, $max_tokens ) {
		// TBT Hub 1.7.0+ with a key in the Drill row of TBT → AI Keys: Drill's
		// own key and model, the Anthropic backup, and the spend log (1.10.0).
		if ( self::uses_hub() ) {
			$result = TBT_AI::text(
				'drill',
				array(
					'system'        => $system,
					'user'          => $user,
					'max_tokens'    => (int) $max_tokens,
					'json'          => true,
					'timeout'       => 150,
					'reasoning'     => 'low',
					// Used only when the Drill row in AI Keys has no model.
					'default_model' => self::model(),
				)
			);
			if ( is_wp_error( $result ) ) {
				return new WP_Error( 'tbtd_api_error', sanitize_text_field( $result->get_error_message() ) );
			}
			return (string) $result['text'];
		}

		$api_key = self::api_key();
		if ( '' === $api_key ) {
			return new WP_Error(
				'tbtd_no_key',
				__( 'No OpenAI API key is set. An administrator can add one under TBT → Translation Drill Settings.', 'translation-drill' )
			);
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 90,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'                 => self::model(),
						'max_completion_tokens' => (int) $max_tokens,
						'response_format'       => array( 'type' => 'json_object' ),
						'messages'              => array(
							array(
								'role'    => 'system',
								'content' => $system,
							),
							array(
								'role'    => 'user',
								'content' => $user,
							),
						),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'tbtd_http_error',
				sprintf(
					/* translators: %s: error message */
					__( 'Could not reach the AI service: %s', 'translation-drill' ),
					$response->get_error_message()
				)
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code ) {
			$detail = isset( $body['error']['message'] ) ? $body['error']['message'] : __( 'unknown error', 'translation-drill' );
			return new WP_Error(
				'tbtd_api_error',
				sprintf(
					/* translators: 1: HTTP status, 2: API error detail */
					__( 'The AI service returned an error (HTTP %1$d): %2$s', 'translation-drill' ),
					$code,
					sanitize_text_field( $detail )
				)
			);
		}

		return isset( $body['choices'][0]['message']['content'] ) ? (string) $body['choices'][0]['message']['content'] : '';
	}

	/**
	 * The fixed instructions. Everything that keeps the exercise usable lives
	 * here: the direction of the task, the highlight contract and the note.
	 *
	 * The one idea the model most often gets wrong is the direction. Students
	 * see the Polish and must arrive at the English, so the Polish has to be
	 * what a Polish speaker would naturally say — not a word-for-word
	 * rendering that gives the English structure away.
	 *
	 * @return string
	 */
	private static function system_prompt() {
		return "You help a Polish teacher of English build a translation exercise for adult Polish learners (around B1–B2).\n"
			. "Students see a POLISH sentence and translate it into English. The English sentence you are given is the target answer.\n\n"
			. "For each English sentence:\n"
			. "1. Write ONE natural Polish sentence with the same meaning, tense and register — what a Polish speaker would actually say. "
			. "Do not translate word for word and do not copy English structures: an idiom becomes the natural Polish equivalent "
			. "(\"I've got a lot on my plate\" → \"Mam dużo na głowie\"). Use correct Polish diacritics and punctuation. "
			. "Use the informal \"ty\" form unless the English is clearly formal.\n"
			. "2. Some English fragments are marked like [fragment|n]. In your Polish sentence, mark the Polish words that express "
			. "each fragment with the SAME number, like [polskie słowa|n]. Every number in the English must appear exactly once in the "
			. "Polish. Mark the shortest natural Polish chunk that carries that meaning. Never mark anything else, never nest or overlap "
			. "marks, and use exactly this bracket syntax. If an English sentence has no marks, the Polish has none either.\n"
			. "3. Write a short note in simple English (B1, at most 25 words) for the student about the marked expression(s): "
			. "meaning, the collocation, or the grammar pattern a Polish speaker is likely to get wrong. Wrap English expressions "
			. "in **double asterisks**. Do not repeat the whole sentence. Do not mention the Polish.\n\n"
			. "Return ONLY a JSON object, no markdown: {\"items\":[{\"pl\":\"...\",\"note\":\"...\"}]} — exactly one item per input "
			. "sentence, in the input order.";
	}

	/**
	 * The per-request part: the teacher's context and the numbered sentences.
	 *
	 * @param string[] $en      English markup.
	 * @param string   $context Context line or ''.
	 * @return string
	 */
	private static function user_prompt( array $en, $context ) {
		$lines = array();
		foreach ( array_values( $en ) as $i => $sentence ) {
			$lines[] = ( $i + 1 ) . '. ' . $sentence;
		}

		$context = trim( (string) $context );
		$intro   = '' !== $context
			? "Context from the teacher (use it to choose vocabulary and register): {$context}\n\n"
			: '';

		return $intro . 'English sentences (' . count( $lines ) . "):\n" . implode( "\n", $lines );
	}

	/**
	 * The fixed instructions for writing sentences.
	 *
	 * Each sentence becomes a target answer that students must produce from
	 * the Polish, so it has to be something a real person would say. The
	 * failure this guards against is the "textbook" sentence with a linking
	 * word or a structure squeezed in to show grammar off — nic na siłę.
	 *
	 * Rule 5 asks for a spread of linkers across the set (cause, result,
	 * contrast, addition — the "Developing an Argument" map). Without it the
	 * model joins almost every sentence with "so". Each linker is used once
	 * per set, and the level ladder keeps formal ones out of A1–B1 drills.
	 *
	 * @return string
	 */
	private static function generate_system_prompt() {
		return "You write English sentences for a Polish teacher of English. Adult Polish students will later see each sentence "
			. "translated into Polish and must say the English. So each sentence you write is a target answer.\n\n"
			. "Rules:\n"
			. "1. Write exactly the number of sentences asked for, at the CEFR level asked for. Vocabulary and grammar must fit the "
			. "level, and so must sentence length: short and simple at A1–A2, longer only where the level allows it.\n"
			. "2. If a vocabulary area is given, every sentence belongs to it. If a grammar topic is given, every sentence uses it, "
			. "naturally.\n"
			. "3. Each sentence contains at least one useful expression, collocation or phrase worth practising.\n"
			. "4. Use natural English that a real person would actually say. Do not squeeze in structures just to show the grammar. "
			. "Nothing forced.\n"
			. "5. Across the set, vary how ideas are connected inside a sentence. Students should meet many different linking words, "
			. "not the same one again and again. Draw on these groups and mix them:\n"
			. "   - cause: because, since, as, due to, owing to, thanks to, on account of, the reason … is\n"
			. "   - result: so, that's why, as a result, which means, therefore, consequently\n"
			. "   - contrast: but, although, even though, though, despite, in spite of, however, even so, on the other hand\n"
			. "   - addition: and, as well as, besides, what's more, not only … but also\n"
			. "   - time and condition: when, while, before, after, as soon as, if, unless\n"
			. "   Use each linking word at most once in the whole set — this includes \"so\" and \"because\". Do not use the same "
			. "group for more than two sentences. A sentence may also have no linking word at all, but most should have one. "
			. "Pick linking words that fit the level: at A1–A2 only and, but, because, so, when, if, before, after; at B1 also "
			. "although, even though, since, as, that's why, as a result, as well as, unless, while; from B2 the whole list.\n"
			. "6. Vary the subjects and the openings: not every sentence starts with \"I\".\n"
			. "7. Use British English spelling, and contractions where they are natural.\n"
			. "8. Never use square brackets or the | character.\n"
			. "9. Do not repeat or closely paraphrase any sentence in the avoid list.\n\n"
			. "Return ONLY a JSON object, no markdown: {\"sentences\":[\"...\",\"...\"]}";
	}

	/**
	 * The per-request part of a generate call.
	 *
	 * @param int      $count      Sentences wanted.
	 * @param string   $level      CEFR level.
	 * @param string   $vocabulary Vocabulary area or ''.
	 * @param string   $grammar    Grammar topic or ''.
	 * @param string[] $avoid      Sentences not to repeat.
	 * @return string
	 */
	private static function generate_user_prompt( $count, $level, $vocabulary, $grammar, array $avoid ) {
		$vocabulary = trim( (string) $vocabulary );
		$grammar    = trim( (string) $grammar );

		$out  = "Level: {$level}\n";
		$out .= 'Number of sentences: ' . (int) $count . "\n";
		$out .= 'Vocabulary area: ' . ( '' !== $vocabulary ? $vocabulary : 'none — general everyday topics' ) . "\n";
		$out .= 'Grammar topic: ' . ( '' !== $grammar ? $grammar : 'none — any grammar natural at this level' ) . "\n";

		$avoid = array_values( $avoid );
		if ( ! empty( $avoid ) ) {
			$lines = array();
			foreach ( $avoid as $i => $sentence ) {
				$lines[] = ( $i + 1 ) . '. ' . $sentence;
			}
			$out .= "\nAvoid list (already in the drill):\n" . implode( "\n", $lines );
		}

		return $out;
	}
}
