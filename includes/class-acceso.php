<?php
/**
 * Validación de acceso al juego.
 *
 * Decide si una persona puede jugar y, si puede, le crea la sesión de carrera.
 *
 * Reglas, en orden:
 *
 * 1. La ventana de participación está abierta (hora de servidor, nunca la del
 *    dispositivo).
 * 2. El número no se pasó del límite de intentos.
 * 3. Turnstile válido, si está configurado.
 * 4. El teléfono está en el padrón, la marca es TVS y hoy es su jornada.
 * 5. No ha jugado antes.
 *
 * @package NavidadTVS
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once NAVIDAD_TVS_PATH . 'includes/class-rate-limit.php';

/**
 * Puerta de entrada al juego.
 */
class NavidadTVS_Acceso {

	/** Vigencia de una sesión emitida, en minutos. */
	const VIGENCIA_MINUTOS = 20;

	/**
	 * Fallos por IP antes de bloquear.
	 *
	 * Alto a propósito: los operadores móviles colombianos usan CGNAT, así que
	 * decenas de participantes legítimos pueden compartir una misma IP de
	 * salida durante la ventana de 90 minutos. Un tope bajo dejaría afuera a
	 * gente que no hizo nada malo. La defensa fina es el tope por teléfono.
	 */
	const TOPE_IP = 60;

	/** Fallos por teléfono antes de bloquear. */
	const TOPE_TELEFONO = 5;

	/** Ventana de los límites, en segundos. */
	const VENTANA_LIMITE = 600;

	/**
	 * Errores que sí cuentan contra el límite de intentos.
	 *
	 * Son los que revelan si un número está en el padrón, que es justo lo que
	 * busca quien enumera teléfonos. Los demás (fuera de horario, nombre mal
	 * escrito, teléfono mal digitado) no dicen nada de nadie y no deben gastar
	 * cupo: si contaran, alguien que insiste a las 11:59 llegaría bloqueado a
	 * las 12:00, que es exactamente cuando necesita entrar.
	 */
	const ERRORES_QUE_CUENTAN = array( 'no_elegible', 'descalificado', 'ya_participo' );

	/** Largo máximo del nombre que digita el participante. */
	const MAX_NOMBRE = 60;

	/** @var NavidadTVS_Database */
	private $database;

	/** @var NavidadTVS_Settings */
	private $settings;

	/**
	 * @param NavidadTVS_Database $database Acceso a datos.
	 * @param NavidadTVS_Settings $settings Configuración.
	 */
	public function __construct( $database, $settings ) {
		$this->database = $database;
		$this->settings = $settings;
	}

	/**
	 * Valida el acceso y crea la sesión.
	 *
	 * Envuelve a validar_interno() para llevar la cuenta de fallos en un solo
	 * sitio: así el contador se alimenta de lo que realmente salió mal, y un
	 * acceso correcto nunca gasta cupo.
	 *
	 * @param array $datos Con 'telefono', 'nombre', 'acepta' y 'turnstile'.
	 * @return array|WP_Error Datos de la sesión, o el motivo del rechazo.
	 */
	public function validar( array $datos ) {
		$ip       = NavidadTVS_Rate_Limit::ip();
		$telefono = NavidadTVS_Plugin::normalizar_telefono( $datos['telefono'] ?? '' );

		$clave_ip  = '' !== $ip ? 'ip:' . $ip : '';
		$clave_tel = '' !== $telefono ? 'tel:' . $telefono : '';

		if ( NavidadTVS_Rate_Limit::bloqueado( $clave_ip, self::TOPE_IP )
			|| NavidadTVS_Rate_Limit::bloqueado( $clave_tel, self::TOPE_TELEFONO ) ) {
			return new WP_Error(
				'demasiados_intentos',
				__( 'Demasiados intentos. Espera unos minutos antes de volver a intentarlo.', 'navidad-tvs' ),
				array( 'status' => 429 )
			);
		}

		$resultado = $this->validar_interno( $datos, $ip, $telefono );

		if ( ! is_wp_error( $resultado ) ) {
			NavidadTVS_Rate_Limit::limpiar( $clave_tel );
			return $resultado;
		}

		if ( in_array( $resultado->get_error_code(), self::ERRORES_QUE_CUENTAN, true ) ) {
			NavidadTVS_Rate_Limit::registrar_fallo( $clave_ip, self::VENTANA_LIMITE );
			NavidadTVS_Rate_Limit::registrar_fallo( $clave_tel, self::VENTANA_LIMITE );
		}

		return $resultado;
	}

	/**
	 * Comprueba las reglas de acceso y crea la sesión.
	 *
	 * @param array  $datos    Datos del formulario.
	 * @param string $ip       IP del visitante.
	 * @param string $telefono Teléfono ya normalizado.
	 * @return array|WP_Error
	 */
	private function validar_interno( array $datos, $ip, $telefono ) {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 )
			: '';

		/*
		 * El teléfono de pruebas se salta la ventana, la jornada y el límite
		 * de un intento. Es lo que permite a diseño y a los ejecutivos entrar
		 * a cualquier hora y repetir cuantas veces quieran.
		 *
		 * Lo que NO se salta: la marca TVS, el estado del padrón y el resto de
		 * validaciones. Y sobre todo, sus carreras no se guardan, así que por
		 * mucho que repita no puede colarse en el ranking ni ganar nada. Es la
		 * propiedad que hace que este atajo sea aceptable: si el número se
		 * filtra, lo peor que pasa es que alguien juegue gratis.
		 */
		$es_prueba = NavidadTVS_Plugin::es_telefono_de_pruebas( $datos['telefono'] ?? '' );

		// --- 1. Ventana de participación -------------------------------------
		if ( ! $es_prueba && ! NavidadTVS_Plugin::ventana_abierta() ) {
			return new WP_Error(
				'fuera_de_horario',
				__( 'En este momento no hay jornada de participación.', 'navidad-tvs' ),
				array( 'status' => 403 )
			);
		}

		// --- 2. Forma de los datos -------------------------------------------
		$nombre = $this->limpiar_nombre( $datos['nombre'] ?? '' );

		if ( empty( $datos['acepta'] ) ) {
			return new WP_Error(
				'sin_terminos',
				__( 'Debes aceptar los términos y condiciones para participar.', 'navidad-tvs' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $nombre ) {
			return new WP_Error(
				'nombre_invalido',
				__( 'Escribe tu nombre para continuar.', 'navidad-tvs' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $telefono ) {
			return new WP_Error(
				'telefono_invalido',
				__( 'Escribe tu número de celular a 10 dígitos.', 'navidad-tvs' ),
				array( 'status' => 400 )
			);
		}

		// --- 3. Turnstile ------------------------------------------------------
		$turnstile = $this->verificar_turnstile( $datos['turnstile'] ?? '', $ip );
		if ( is_wp_error( $turnstile ) ) {
			return $turnstile;
		}

		// --- 4. Elegibilidad ---------------------------------------------------
		$participante = $this->database->buscar_participante_por_telefono( $telefono );

		/*
		 * Un solo mensaje para "no está en el padrón", "es de otra marca" y
		 * "hoy no es su jornada". Distinguirlos convertiría el formulario en un
		 * buscador de quién compró una moto TVS.
		 */
		$no_elegible = new WP_Error(
			'no_elegible',
			__( 'Este número no está habilitado para participar hoy. Si compraste una moto TVS y crees que es un error, escríbenos por los canales de atención.', 'navidad-tvs' ),
			array( 'status' => 403 )
		);

		if ( null === $participante ) {
			return $no_elegible;
		}

		if ( strtoupper( $participante['marca'] ) !== NAVIDAD_TVS_MARCA ) {
			return $no_elegible;
		}

		$hoy = NavidadTVS_Plugin::hoy();

		if ( ! $es_prueba && ! $this->puede_jugar_hoy( $participante, $hoy ) ) {
			return $no_elegible;
		}

		if ( 'descalificado' === $participante['estado'] ) {
			return new WP_Error(
				'descalificado',
				__( 'Tu participación fue descalificada. Escríbenos por los canales de atención si necesitas más información.', 'navidad-tvs' ),
				array( 'status' => 403 )
			);
		}

		// --- 5. Un intento por jornada -------------------------------------------
		/*
		 * Antes era un intento en toda la campaña. Con las revanchas pasa a ser
		 * uno POR JORNADA: haber jugado el lunes no impide volver el sábado de
		 * revancha, pero dentro del mismo día nadie juega dos veces.
		 *
		 * Las dos comprobaciones hacen falta y comprueban cosas distintas.
		 * tiene_score_en dice si llegó a enviar un resultado;
		 * tiene_sesion_consumida_en, si llegó a arrancar la carrera. Quien
		 * arranca y cierra la pestaña gastó su intento igual, y sin la segunda
		 * podría volver a entrar tantas veces como quisiera hasta que le
		 * saliera una pista que le gustara.
		 */
		$ya_jugo = new WP_Error(
			'ya_participo',
			__( 'Este número ya participó hoy. Cada persona tiene un solo intento por jornada.', 'navidad-tvs' ),
			array( 'status' => 409 )
		);

		if ( ! $es_prueba && $this->database->tiene_score_en( (int) $participante['id'], $hoy ) ) {
			return $ya_jugo;
		}

		if ( ! $es_prueba && $this->database->tiene_sesion_consumida_en( (int) $participante['id'], $hoy ) ) {
			return $ya_jugo;
		}

		// --- 6. Sesión ------------------------------------------------------------
		$sesion = $this->obtener_o_crear_sesion( $participante, $nombre, $ip, $ua, $hoy, $es_prueba );

		if ( is_wp_error( $sesion ) ) {
			return $sesion;
		}

		return array(
			'token'          => $sesion['nonce'],
			'nombre'         => $sesion['nombre_digitado'],
			'duracion'       => NAVIDAD_TVS_DURACION_SEGUNDOS,
			'vigencia'       => self::VIGENCIA_MINUTOS * MINUTE_IN_SECONDS,
			'cierre_jornada' => $this->settings->get( 'hora_fin' ),
			// El navegador lo usa para avisar en pantalla de que esto no cuenta.
			'pruebas'        => $es_prueba,
		);
	}

	/**
	 * Arranca la carrera: consume el intento y entrega el seed de la pista.
	 *
	 * El seed no se entrega en el acceso sino aquí, al pulsar "Iniciar
	 * carrera". Así nadie puede estudiar la pista antes de correrla.
	 *
	 * Este es el punto exacto en que se gasta el único intento. Entrar y cerrar
	 * la pestaña no lo consume; pulsar el botón sí.
	 *
	 * @param string $token Nonce que devolvió el acceso.
	 * @return array|WP_Error
	 */
	public function iniciar_carrera( $token ) {
		/*
		 * La comprobación del horario va DESPUÉS de leer la sesión, no antes.
		 *
		 * Para saber si este token es del teléfono de pruebas hay que mirar de
		 * quién es la sesión, y eso exige leerla. Leerla no concede nada: lo
		 * que gasta el intento es consumir_sesion(), bastante más abajo, y el
		 * horario sigue cortando antes de llegar ahí.
		 */
		$sesion = $this->database->buscar_sesion_por_nonce( (string) $token );

		if ( null === $sesion ) {
			return new WP_Error(
				'sesion_invalida',
				__( 'Tu sesión no es válida. Vuelve a ingresar tus datos.', 'navidad-tvs' ),
				array( 'status' => 403 )
			);
		}

		/*
		 * Si la sesión es del teléfono de pruebas, el resultado ya existente
		 * no la bloquea: eso es justamente lo que se quiere, poder repetir.
		 * Se resuelve desde el participante de la sesión porque aquí no llega
		 * el teléfono, solo el token.
		 */
		$participante_sesion = $this->database->buscar_participante( (int) $sesion['participante_id'] );

		$es_prueba = $participante_sesion
			&& NavidadTVS_Plugin::es_telefono_de_pruebas( $participante_sesion['telefono'] );

		if ( ! $es_prueba && ! NavidadTVS_Plugin::ventana_abierta() ) {
			return new WP_Error(
				'fuera_de_horario',
				__( 'La jornada de participación ya terminó.', 'navidad-tvs' ),
				array( 'status' => 403 )
			);
		}

		if ( 'emitida' !== $sesion['estado'] ) {
			return new WP_Error(
				'ya_participo',
				__( 'Esta sesión ya se usó. Cada persona tiene un solo intento.', 'navidad-tvs' ),
				array( 'status' => 409 )
			);
		}

		$limite = new DateTimeImmutable( $sesion['creada_en'], new DateTimeZone( 'UTC' ) );
		$limite = $limite->modify( '+' . self::VIGENCIA_MINUTOS . ' minutes' );

		if ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) > $limite ) {
			return new WP_Error(
				'sesion_expirada',
				__( 'Tu sesión caducó. Vuelve a ingresar tus datos.', 'navidad-tvs' ),
				array( 'status' => 403 )
			);
		}

		if ( ! $es_prueba && $this->database->tiene_score_en( (int) $sesion['participante_id'], (string) $sesion['fecha_concurso'] ) ) {
			return new WP_Error(
				'ya_participo',
				__( 'Este número ya participó hoy. Cada persona tiene un solo intento por jornada.', 'navidad-tvs' ),
				array( 'status' => 409 )
			);
		}

		// El UPDATE condicionado es lo que hace de esto una operación atómica:
		// si el botón se pulsa dos veces, solo la primera consume la sesión.
		if ( ! $this->database->consumir_sesion( (int) $sesion['id'] ) ) {
			return new WP_Error(
				'ya_participo',
				__( 'Esta sesión ya se usó. Cada persona tiene un solo intento.', 'navidad-tvs' ),
				array( 'status' => 409 )
			);
		}

		return array(
			'seed'     => (int) $sesion['seed'],
			'nombre'   => $sesion['nombre_digitado'],
			'ticks'    => NAVIDAD_TVS_TOTAL_TICKS,
			'duracion' => NAVIDAD_TVS_DURACION_SEGUNDOS,
		);
	}

	/**
	 * Si un participante está habilitado para jugar en una fecha.
	 *
	 * Tres caminos, y basta con uno:
	 *
	 * 1. Es su jornada, la que traía el padrón. El caso normal.
	 * 2. Hay revancha individual para él ese día. Se concede a mano desde el
	 *    panel y sirve para atender un reclamo concreto.
	 * 3. Es jornada de revancha general y él todavía no ha ganado nada.
	 *
	 * El punto 3 lleva dos condiciones que conviene explicar.
	 *
	 * La primera: quien ya ganó no vuelve. La revancha es "para quien no pudo
	 * participar o no ganó", así que premiar dos veces a la misma persona
	 * saldría de lo acordado. Se mira si tiene algún resultado MARCADO como
	 * ganador, no si quedó entre los primeros: el ganador lo decide el
	 * organizador a mano, y hasta que no lo marca no hay ganador.
	 *
	 * La segunda: solo entran quienes ya tenían jornada asignada antes de esa
	 * fecha. Un comprador cuyo día es la semana que viene no ha perdido nada
	 * todavía, así que una revancha no le devuelve nada; adelantarle el turno
	 * le daría dos oportunidades en vez de una.
	 *
	 * @param array  $participante Fila del padrón.
	 * @param string $fecha        Jornada Y-m-d.
	 * @return bool
	 */
	private function puede_jugar_hoy( array $participante, $fecha ) {
		if ( $participante['fecha_concurso'] === $fecha ) {
			return true;
		}

		$id = (int) $participante['id'];

		if ( $this->database->hay_revancha_individual( $id, $fecha ) ) {
			return true;
		}

		if ( ! $this->database->hay_revancha_general( $fecha ) ) {
			return false;
		}

		if ( $participante['fecha_concurso'] > $fecha ) {
			return false;
		}

		return ! $this->database->es_ganador( $id );
	}

	/**
	 * Reutiliza la sesión vigente del participante o crea una nueva.
	 *
	 * Reutilizarla importa: si cada recarga creara una sesión, alguien que
	 * refresque la página tres veces dejaría tres filas huérfanas y la
	 * auditoría se ensucia.
	 *
	 * La sesión queda en estado 'emitida'. El intento se marca consumido
	 * cuando arranca la carrera, no ahora: entrar y cerrar la pestaña sin
	 * jugar no debería gastar la única oportunidad.
	 *
	 * La jornada se pasa aparte y no se saca del padrón: en una revancha, la
	 * jornada que cuenta es la de HOY, no la que traía el archivo. Sacarla del
	 * padrón guardaría la carrera de revancha con la fecha del día original y
	 * el ranking del sábado enseñaría resultados del lunes.
	 *
	 * @param array  $participante Fila del padrón.
	 * @param string $nombre       Nombre digitado.
	 * @param string $ip           IP del visitante.
	 * @param string $ua           User agent.
	 * @param string $jornada      Fecha en la que se está jugando, Y-m-d.
	 * @param bool   $es_prueba    Si es el teléfono de pruebas.
	 * @return array|WP_Error
	 */
	private function obtener_o_crear_sesion( $participante, $nombre, $ip, $ua, $jornada, $es_prueba = false ) {
		/*
		 * El teléfono de pruebas no reutiliza la sesión. Reutilizarla hacía que
		 * dos pestañas abiertas a la vez recibieran el mismo token: la primera
		 * arrancaba la carrera y consumía la sesión, y la segunda fallaba con
		 * "Esta sesión ya se usó". Cada entrada de pruebas tiene que poder correr
		 * por su cuenta, así que cada una recibe su propia sesión.
		 *
		 * Para los participantes sí se reutiliza, a propósito: la sesión vigente
		 * evita que refrescar la página deje filas huérfanas.
		 */
		if ( ! $es_prueba ) {
			$vigente = $this->database->sesion_vigente_de( (int) $participante['id'], self::VIGENCIA_MINUTOS, $jornada );

			if ( null !== $vigente ) {
				return $vigente;
			}
		}

		$nonce = bin2hex( random_bytes( 32 ) );

		$id = $this->database->crear_sesion(
			array(
				'participante_id'  => (int) $participante['id'],
				'fecha_concurso'   => $jornada,
				'nombre_digitado'  => $nombre,
				// uint32: es lo que consume el PRNG mulberry32 del juego.
				'seed'             => random_int( 0, 4294967295 ),
				'nonce'            => $nonce,
				'acepto_terminos'  => 1,
				'terminos_version' => (string) $this->settings->get( 'terminos_version' ),
				'ip'               => $ip,
				'user_agent'       => $ua,
			)
		);

		if ( ! $id ) {
			return new WP_Error(
				'sesion',
				__( 'No se pudo iniciar la sesión de juego. Inténtalo de nuevo.', 'navidad-tvs' ),
				array( 'status' => 500 )
			);
		}

		/*
		 * Se devuelve la sesión que se acaba de crear, buscada por su token, y
		 * no "la más reciente del participante": con dos entradas a la vez, esa
		 * podría ser la de la otra pestaña.
		 */
		return $this->database->buscar_sesion_por_nonce( $nonce );
	}

	/**
	 * Limpia el nombre que digita el participante.
	 *
	 * Es texto libre que va a aparecer en el ranking y en la pantalla final,
	 * así que se recorta y se le quita cualquier etiqueta.
	 *
	 * @param string $nombre Valor crudo.
	 * @return string
	 */
	private function limpiar_nombre( $nombre ) {
		$nombre = wp_strip_all_tags( (string) $nombre );
		$nombre = preg_replace( '/\s+/u', ' ', $nombre );
		$nombre = trim( $nombre );

		if ( function_exists( 'mb_substr' ) ) {
			$nombre = mb_substr( $nombre, 0, self::MAX_NOMBRE );
		} else {
			$nombre = substr( $nombre, 0, self::MAX_NOMBRE );
		}

		// Al menos dos caracteres que sean letras.
		if ( ! preg_match( '/\p{L}{2,}/u', $nombre ) ) {
			return '';
		}

		return $nombre;
	}

	/**
	 * Verifica el token de Cloudflare Turnstile.
	 *
	 * Si no hay claves configuradas, la verificación se omite: así el entorno
	 * de desarrollo funciona sin cuenta de Cloudflare.
	 *
	 * @param string $token Token que envía el widget.
	 * @param string $ip    IP del visitante.
	 * @return true|WP_Error
	 */
	private function verificar_turnstile( $token, $ip ) {
		$secreto = (string) $this->settings->get( 'turnstile_secret_key' );

		if ( '' === $secreto ) {
			return true;
		}

		if ( '' === $token ) {
			return new WP_Error(
				'turnstile',
				__( 'No se pudo comprobar que eres una persona. Recarga la página e inténtalo de nuevo.', 'navidad-tvs' ),
				array( 'status' => 400 )
			);
		}

		$respuesta = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'timeout' => 8,
				'body'    => array(
					'secret'   => $secreto,
					'response' => $token,
					'remoteip' => $ip,
				),
			)
		);

		if ( is_wp_error( $respuesta ) ) {
			/*
			 * Cloudflare caído no puede dejar sin jugar a toda la jornada: son
			 * 90 minutos al día y no hay reintentos. Se deja pasar y se registra
			 * para poder auditarlo después.
			 */
			error_log( '[navidad-tvs] Turnstile inaccesible: ' . $respuesta->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return true;
		}

		$cuerpo = json_decode( wp_remote_retrieve_body( $respuesta ), true );

		if ( empty( $cuerpo['success'] ) ) {
			return new WP_Error(
				'turnstile',
				__( 'No se pudo comprobar que eres una persona. Recarga la página e inténtalo de nuevo.', 'navidad-tvs' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Describe la próxima apertura de la ventana, para el aviso de fuera de
	 * horario.
	 *
	 * @return array Con 'abierta', 'mensaje', 'horario' y 'rango'.
	 */
	public function estado_ventana() {
		$abierta = NavidadTVS_Plugin::ventana_abierta();
		$inicio  = (string) $this->settings->get( 'hora_inicio' );
		$fin     = (string) $this->settings->get( 'hora_fin' );

		$horario = sprintf(
			/* translators: 1: hora de inicio, 2: hora de fin */
			__( 'de %1$s a %2$s', 'navidad-tvs' ),
			$this->hora_legible( $inicio ),
			$this->hora_legible( $fin )
		);

		$rango = $this->rango_legible();

		if ( $abierta ) {
			return array(
				'abierta' => true,
				'mensaje' => '',
				'horario' => $horario,
				'rango'   => $rango,
			);
		}

		if ( $this->settings->get( 'concurso_congelado' ) ) {
			return array(
				'abierta' => false,
				'mensaje' => __( 'El concurso está cerrado por el momento.', 'navidad-tvs' ),
				'horario' => $horario,
				'rango'   => $rango,
			);
		}

		return array(
			'abierta' => false,
			'mensaje' => $this->mensaje_cerrado( $inicio ),
			'horario' => $horario,
			'rango'   => $rango,
		);
	}

	/**
	 * Aviso de por qué está cerrado ahora mismo.
	 *
	 * El rango de fechas manda sobre el horario diario: a quien entra en
	 * noviembre no le sirve saber que las jornadas son de 12:00 a 1:30, le
	 * sirve saber que el concurso arranca en diciembre.
	 *
	 * @param string $hora_inicio Hora de apertura, formato H:i.
	 * @return string
	 */
	private function mensaje_cerrado( $hora_inicio ) {
		$hoy    = NavidadTVS_Plugin::hoy();
		$inicio = (string) $this->settings->get( 'fecha_inicio' );
		$fin    = (string) $this->settings->get( 'fecha_fin' );

		if ( '' !== $inicio && $hoy < $inicio ) {
			return sprintf(
				/* translators: %s: fecha de inicio del concurso */
				__( 'El concurso empieza el %s.', 'navidad-tvs' ),
				$this->fecha_legible( $inicio )
			);
		}

		if ( '' !== $fin && $hoy > $fin ) {
			return __( 'El concurso ya terminó. Gracias a todos los que participaron.', 'navidad-tvs' );
		}

		return $this->mensaje_proxima_apertura( $hora_inicio );
	}

	/**
	 * El rango de fechas en una frase, o cadena vacía si no hay rango.
	 *
	 * @return string
	 */
	private function rango_legible() {
		$inicio = (string) $this->settings->get( 'fecha_inicio' );
		$fin    = (string) $this->settings->get( 'fecha_fin' );

		if ( '' !== $inicio && '' !== $fin ) {
			return sprintf(
				/* translators: 1: fecha de inicio, 2: fecha de fin */
				__( 'Del %1$s al %2$s.', 'navidad-tvs' ),
				$this->fecha_legible( $inicio ),
				$this->fecha_legible( $fin )
			);
		}

		if ( '' !== $inicio ) {
			return sprintf(
				/* translators: %s: fecha de inicio */
				__( 'A partir del %s.', 'navidad-tvs' ),
				$this->fecha_legible( $inicio )
			);
		}

		if ( '' !== $fin ) {
			return sprintf(
				/* translators: %s: fecha de fin */
				__( 'Hasta el %s.', 'navidad-tvs' ),
				$this->fecha_legible( $fin )
			);
		}

		return '';
	}

	/**
	 * Arma el aviso de cuándo vuelve a abrir.
	 *
	 * Solo se llama cuando hoy cae dentro del rango del concurso, así que lo
	 * único que hay que vigilar es no prometer una jornada que ya no existe:
	 * el último día, pasada la hora de cierre, la respuesta no es "el lunes"
	 * sino que se acabó.
	 *
	 * @param string $hora_inicio Hora de apertura, formato H:i.
	 * @return string
	 */
	private function mensaje_proxima_apertura( $hora_inicio ) {
		$ahora  = NavidadTVS_Plugin::ahora();
		$dias   = (array) $this->settings->get( 'dias_habiles' );
		$inicio = $hora_inicio;

		// Hoy es día hábil y todavía no abre.
		if ( in_array( (int) $ahora->format( 'N' ), $dias, true ) && $ahora->format( 'H:i' ) < $inicio ) {
			return sprintf(
				/* translators: %s: hora de apertura */
				__( 'La jornada de hoy abre a las %s', 'navidad-tvs' ),
				$this->hora_legible( $inicio )
			);
		}

		$fin = (string) $this->settings->get( 'fecha_fin' );

		// Buscar el próximo día hábil, mirando como mucho una semana adelante.
		for ( $i = 1; $i <= 7; $i++ ) {
			$candidato = $ahora->modify( "+{$i} day" );

			if ( '' !== $fin && $candidato->format( 'Y-m-d' ) > $fin ) {
				break;
			}

			if ( in_array( (int) $candidato->format( 'N' ), $dias, true ) ) {
				return sprintf(
					/* translators: 1: nombre del día, 2: hora de apertura */
					__( 'La próxima jornada es el %1$s a las %2$s', 'navidad-tvs' ),
					$this->nombre_dia( (int) $candidato->format( 'N' ) ),
					$this->hora_legible( $inicio )
				);
			}
		}

		if ( '' !== $fin ) {
			return sprintf(
				/* translators: %s: último día del concurso */
				__( 'Hoy fue la última jornada. El concurso cierra el %s.', 'navidad-tvs' ),
				$this->fecha_legible( $fin )
			);
		}

		return __( 'Consulta los términos y condiciones para conocer las fechas de participación.', 'navidad-tvs' );
	}

	/**
	 * Pasa una hora H:i a formato de 12 horas.
	 *
	 * @param string $hora Formato H:i.
	 * @return string
	 */
	private function hora_legible( $hora ) {
		// Devuelve "1:30 p. m." con su punto final. Quien la use al cerrar una
		// frase no debe agregar otro: en español la abreviatura lo absorbe.
		$partes = explode( ':', (string) $hora );
		$h      = isset( $partes[0] ) ? (int) $partes[0] : 0;
		$m      = isset( $partes[1] ) ? (int) $partes[1] : 0;

		$sufijo = $h >= 12 ? 'p. m.' : 'a. m.';
		$h12    = $h % 12;
		$h12    = 0 === $h12 ? 12 : $h12;

		return 0 === $m
			? sprintf( '%d:00 %s', $h12, $sufijo )
			: sprintf( '%d:%02d %s', $h12, $m, $sufijo );
	}

	/**
	 * Pasa una fecha Y-m-d a "24 de diciembre de 2026".
	 *
	 * @param string $fecha Formato Y-m-d.
	 * @return string
	 */
	private function fecha_legible( $fecha ) {
		return NavidadTVS_Plugin::fecha_legible( $fecha );
	}

	/**
	 * Nombre del día de la semana.
	 *
	 * @param int $n 1 (lunes) a 7 (domingo).
	 * @return string
	 */
	private function nombre_dia( $n ) {
		$nombres = array(
			1 => __( 'lunes', 'navidad-tvs' ),
			2 => __( 'martes', 'navidad-tvs' ),
			3 => __( 'miércoles', 'navidad-tvs' ),
			4 => __( 'jueves', 'navidad-tvs' ),
			5 => __( 'viernes', 'navidad-tvs' ),
			6 => __( 'sábado', 'navidad-tvs' ),
			7 => __( 'domingo', 'navidad-tvs' ),
		);

		return isset( $nombres[ $n ] ) ? $nombres[ $n ] : '';
	}
}
