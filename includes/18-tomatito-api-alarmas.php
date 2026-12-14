<?php

function tomatito_ensure_alarma_end_date_column() {
    global $wpdb;
    $table = $wpdb->prefix . 'tomatito_alarmas';

    $column_exists = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'end_date'",
        DB_NAME,
        $table
    ) );

    if ( ! $column_exists ) {
        $wpdb->query( "ALTER TABLE $table ADD COLUMN end_date DATE NULL DEFAULT NULL" );
    }
}
add_action( 'init', 'tomatito_ensure_alarma_end_date_column' );

function tomatito_ensure_alarma_start_date_column() {
    global $wpdb;
    $table = $wpdb->prefix . 'tomatito_alarmas';

    $column_exists = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'start_date'",
        DB_NAME,
        $table
    ) );

    if ( ! $column_exists ) {
        $wpdb->query( "ALTER TABLE $table ADD COLUMN start_date DATE NULL DEFAULT NULL AFTER sun" );
    }
}
add_action( 'init', 'tomatito_ensure_alarma_start_date_column' );

// ─────────────────────────────────────────────────────────────────────────────
// MIGRAÇÃO: garante que a coluna 'sound' existe na tabela de alarmas.
// ─────────────────────────────────────────────────────────────────────────────
function tomatito_ensure_alarma_sound_column() {
    global $wpdb;
    $table = $wpdb->prefix . 'tomatito_alarmas';

    $column_exists = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'sound'",
        DB_NAME,
        $table
    ) );

    if ( ! $column_exists ) {
        $wpdb->query( "ALTER TABLE $table ADD COLUMN sound VARCHAR(20) NULL DEFAULT 'default'" );
    }
}
add_action( 'init', 'tomatito_ensure_alarma_sound_column' );

// ─────────────────────────────────────────────────────────────────────────────
// MIGRAÇÃO: garante que a coluna 'reminder_minutes' existe na tabela de
// alarmas — permite ao usuário escolher de quanto em quanto tempo a alarma
// insiste (padrão 5 min) em vez de ficar fixo no código.
// ─────────────────────────────────────────────────────────────────────────────
function tomatito_ensure_alarma_reminder_minutes_column() {
    global $wpdb;
    $table = $wpdb->prefix . 'tomatito_alarmas';

    $column_exists = $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'reminder_minutes'",
        DB_NAME,
        $table
    ) );

    if ( ! $column_exists ) {
        $wpdb->query( "ALTER TABLE $table ADD COLUMN reminder_minutes INT NULL DEFAULT 5" );
    }
}
add_action( 'init', 'tomatito_ensure_alarma_reminder_minutes_column' );

/** Normaliza o valor recebido do front-end: inteiro entre 1 e 120 minutos, com 5 como padrão seguro. */
function tomatito_sanitize_reminder_minutes( $value ) {
    if ( ! isset( $value ) || '' === $value ) {
        return 5;
    }
    $minutes = (int) $value;
    if ( $minutes < 1 )   return 1;
    if ( $minutes > 120 ) return 120;
    return $minutes;
}


add_action('rest_api_init', function () {

    $table = $GLOBALS['wpdb']->prefix . 'tomatito_alarmas';

    register_rest_route('tomatito/v1', '/alarmas', array(
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function () use ($table) {

            global $wpdb;
            $user_id = get_current_user_id();
			if ( ! $user_id ) {
				return array( 'success' => false, 'message' => 'No autorizado' );
			}

            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM $table
                     WHERE user_id = %d
                     ORDER BY time ASC",
                    $user_id
                ),
                ARRAY_A
            );

            foreach ( $rows as &$row ) {
                $row['time_label']   = tomatito_alarma_format_time( $row['time'] );
                $row['repeat_label'] = tomatito_alarma_format_repeat( $row );
            }

            return array( 'success' => true, 'data' => $rows );
        },
    ));

    register_rest_route('tomatito/v1', '/alarmas', array(
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => function ( WP_REST_Request $request ) use ($table) {

            global $wpdb;
            $user_id = get_current_user_id();
			if ( ! $user_id ) {
				return array( 'success' => false, 'message' => 'No autorizado' );
			}
            $body    = $request->get_json_params();

            if ( empty( $body['name'] ) ) {
                return array( 'success' => false, 'message' => 'El nombre es obligatorio' );
            }

            if ( empty( $body['time'] ) ) {
                return array( 'success' => false, 'message' => 'La hora es obligatoria' );
            }

            if ( tomatito_alarma_sin_dias( $body ) ) {
                return array( 'success' => false, 'message' => 'Elige al menos un día' );
            }

            $start_date = null;
            if ( ! empty( $body['start_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $body['start_date'] ) ) {
                $start_date = sanitize_text_field( $body['start_date'] );
            }

            $end_date = null;
            if ( ! empty( $body['end_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $body['end_date'] ) ) {
                $end_date = sanitize_text_field( $body['end_date'] );
            }

            if ( $start_date && $end_date && $start_date > $end_date ) {
                return array( 'success' => false, 'message' => 'La fecha de inicio no puede ser posterior a la fecha límite' );
            }

            $sonidos_permitidos = array( 'default', 'clasico', 'campana', 'digital', 'suave', 'silent', 'vibracion' );
            $sound = ( isset( $body['sound'] ) && in_array( $body['sound'], $sonidos_permitidos, true ) )
                ? $body['sound']
                : 'default';

            $wpdb->insert( $table, array(
                'user_id'          => $user_id,
                'name'             => sanitize_text_field( $body['name'] ),
                'time'             => sanitize_text_field( $body['time'] ),
                'is_active'        => isset( $body['is_active'] ) ? (int) $body['is_active'] : 1,
                'repeat_mode'      => sanitize_text_field( $body['repeat_mode'] ?? 'none' ),
                'start_date'       => $start_date,
                'end_date'         => $end_date,
                'sound'            => $sound,
                'reminder_minutes' => tomatito_sanitize_reminder_minutes( $body['reminder_minutes'] ?? null ),
                'mon'              => (int) ( $body['mon'] ?? 0 ),
                'tue'              => (int) ( $body['tue'] ?? 0 ),
                'wed'              => (int) ( $body['wed'] ?? 0 ),
                'thu'              => (int) ( $body['thu'] ?? 0 ),
                'fri'              => (int) ( $body['fri'] ?? 0 ),
                'sat'              => (int) ( $body['sat'] ?? 0 ),
                'sun'              => (int) ( $body['sun'] ?? 0 ),
            ));

            $id  = $wpdb->insert_id;
            $row = $wpdb->get_row(
                $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ),
                ARRAY_A
            );

            tomatito_alarma_saltar_hoy( $user_id, $row );

            return array( 'success' => true, 'data' => $row, 'message' => 'Alarma creada' );
        },
    ));

    register_rest_route('tomatito/v1', '/alarmas/(?P<id>\d+)', array(
        'methods'             => 'PUT',
        'permission_callback' => '__return_true',
        'callback'            => function ( WP_REST_Request $request ) use ($table) {

            global $wpdb;
            $user_id = get_current_user_id();
			if ( ! $user_id ) {
				return array( 'success' => false, 'message' => 'No autorizado' );
			}
            $id      = (int) $request->get_param('id');
            $body    = $request->get_json_params();

            $exists = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM $table WHERE id = %d AND user_id = %d",
                    $id, $user_id
                )
            );

            if ( ! $exists ) {
                return array( 'success' => false, 'message' => 'Alarma no encontrada' );
            }

            if ( tomatito_alarma_sin_dias( $body ) ) {
                return array( 'success' => false, 'message' => 'Elige al menos un día' );
            }

            $start_date = null;
            if ( ! empty( $body['start_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $body['start_date'] ) ) {
                $start_date = sanitize_text_field( $body['start_date'] );
            }

            $end_date = null;
            if ( ! empty( $body['end_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $body['end_date'] ) ) {
                $end_date = sanitize_text_field( $body['end_date'] );
            }

            if ( $start_date && $end_date && $start_date > $end_date ) {
                return array( 'success' => false, 'message' => 'La fecha de inicio no puede ser posterior a la fecha límite' );
            }

            $sonidos_permitidos = array( 'default', 'clasico', 'campana', 'digital', 'suave', 'silent', 'vibracion' );
            $sound = ( isset( $body['sound'] ) && in_array( $body['sound'], $sonidos_permitidos, true ) )
                ? $body['sound']
                : 'default';

            $wpdb->update( $table, array(
                'name'             => sanitize_text_field( $body['name'] ?? '' ),
                'time'             => sanitize_text_field( $body['time'] ?? '07:00:00' ),
                'is_active'        => (int) ( $body['is_active'] ?? 1 ),
                'repeat_mode'      => sanitize_text_field( $body['repeat_mode'] ?? 'none' ),
                'start_date'       => $start_date,
                'end_date'         => $end_date,
                'sound'            => $sound,
                'reminder_minutes' => tomatito_sanitize_reminder_minutes( $body['reminder_minutes'] ?? null ),
                'mon'         => (int) ( $body['mon'] ?? 0 ),
                'tue'         => (int) ( $body['tue'] ?? 0 ),
                'wed'         => (int) ( $body['wed'] ?? 0 ),
                'thu'         => (int) ( $body['thu'] ?? 0 ),
                'fri'         => (int) ( $body['fri'] ?? 0 ),
                'sat'         => (int) ( $body['sat'] ?? 0 ),
                'sun'         => (int) ( $body['sun'] ?? 0 ),
            ), array( 'id' => $id ) );

            $row = $wpdb->get_row(
                $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ),
                ARRAY_A
            );

            tomatito_alarma_saltar_hoy( $user_id, $row );

            return array( 'success' => true, 'data' => $row, 'message' => 'Alarma actualizada' );
        },
    ));

    register_rest_route('tomatito/v1', '/alarmas/(?P<id>\d+)', array(
        'methods'             => 'DELETE',
        'permission_callback' => '__return_true',
        'callback'            => function ( WP_REST_Request $request ) use ($table) {

            global $wpdb;
            $user_id = get_current_user_id();
			if ( ! $user_id ) {
				return array( 'success' => false, 'message' => 'No autorizado' );
			}
            $id      = (int) $request->get_param('id');

            $alarma = $wpdb->get_row(
                $wpdb->prepare( "SELECT * FROM $table WHERE id = %d AND user_id = %d", $id, $user_id ),
                ARRAY_A
            );
            $deleted = $wpdb->delete( $table, array( 'id' => $id, 'user_id' => $user_id ) );

            if ( ! $deleted ) {
                return array( 'success' => false, 'message' => 'Alarma no encontrada' );
            }
            tomatito_alarma_callar( $user_id, $alarma );

            return array( 'success' => true, 'message' => 'Alarma eliminada' );
        },
    ));

    register_rest_route('tomatito/v1', '/alarmas/(?P<id>\d+)/toggle', array(
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => function ( WP_REST_Request $request ) use ($table) {

            global $wpdb;
            $user_id = get_current_user_id();
			if ( ! $user_id ) {
				return array( 'success' => false, 'message' => 'No autorizado' );
			}
            $id      = (int) $request->get_param('id');

            $alarma = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM $table WHERE id = %d AND user_id = %d",
                    $id, $user_id
                )
            );

            if ( ! $alarma ) {
                return array( 'success' => false, 'message' => 'Alarma no encontrada' );
            }

            $new_state = $alarma->is_active ? 0 : 1;

            $wpdb->update( $table,
                array( 'is_active' => $new_state ),
                array( 'id' => $id )
            );

            if ( $new_state ) {
                tomatito_alarma_saltar_hoy( $user_id, (array) $alarma );
            } else {
                tomatito_alarma_callar( $user_id, (array) $alarma );
            }

            return array(
                'success'   => true,
                'is_active' => $new_state,
                'message'   => $new_state ? 'Alarma activada' : 'Alarma desactivada',
            );
        },
    ));
	
    // ─── DETENER (sincroniza "Detener alarma" entre web y móvil) ──────────────
    // Antes el "detenida" vivía solo en el localStorage de cada navegador, así
    // que detenerla en un dispositivo no la paraba en los demás. Se guarda el
    // instante en que se detuvo (user_meta); /alarmas/upcoming devuelve
    // 'detenida' = true mientras ese instante sea posterior a la hora de hoy
    // de la alarma, y mañana vuelve a sonar sola. Una "Sin repetición" era solo
    // para esa vez: al detenerla se quita de la lista.
    register_rest_route('tomatito/v1', '/alarmas/(?P<id>\d+)/detener', array(
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => function ( WP_REST_Request $request ) use ($table) {
            global $wpdb;
            $user_id = get_current_user_id();
            if ( ! $user_id ) {
                return array( 'success' => false, 'message' => 'No autorizado' );
            }
            $id = (int) $request->get_param('id');

            $alarma = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM $table WHERE id = %d AND user_id = %d", $id, $user_id
            ), ARRAY_A );
            if ( ! $alarma ) {
                return array( 'success' => false, 'message' => 'Alarma no encontrada' );
            }

            $map = get_user_meta( $user_id, 'tomatito_alarmas_detenidas', true );
            if ( ! is_array( $map ) ) {
                $map = array();
            }

            if ( $alarma['repeat_mode'] === 'none' && tomatito_alarma_esta_sonando( $alarma, (int) ( $map[ $id ] ?? 0 ) ) ) {
                $wpdb->delete( $table, array( 'id' => $id, 'user_id' => $user_id ) );
                tomatito_alarma_callar( $user_id, $alarma );
                unset( $map[ $id ] );
                update_user_meta( $user_id, 'tomatito_alarmas_detenidas', $map );
                return array( 'success' => true, 'eliminada' => true, 'message' => 'Alarma detenida' );
            }

            $map[ $id ] = time();
            update_user_meta( $user_id, 'tomatito_alarmas_detenidas', $map );

            return array( 'success' => true, 'message' => 'Alarma detenida' );
        },
    ));

    register_rest_route('tomatito/v1', '/alarmas/upcoming', array(
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => function () use ($table) {

            global $wpdb;
            $user_id = get_current_user_id();
			if ( ! $user_id ) {
				return array( 'success' => false, 'message' => 'No autorizado' );
			}
            $tz    = wp_timezone();
            $ahora = new DateTimeImmutable( 'now', $tz );
            $hoy   = $ahora->setTime( 0, 0 );

            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM $table
                 WHERE user_id   = %d
                   AND is_active = 1
                 ORDER BY time ASC, id ASC",
                $user_id
            ), ARRAY_A );

            $detenidas = get_user_meta( $user_id, 'tomatito_alarmas_detenidas', true );
            if ( ! is_array( $detenidas ) ) {
                $detenidas = array();
            }

            $faltan   = array(); // suenan hoy, más tarde
            $pasadas  = array(); // suenan hoy y su hora ya llegó
            $proximas = array(); // la siguiente vez que suena cada una, sea hoy u otro día

            foreach ( $rows as $row ) {

                $item = array(
                    'id'               => (int) $row['id'],
                    'name'             => $row['name'],
                    'time'             => substr( $row['time'], 0, 5 ),
                    'sound'            => $row['sound'],
                    'reminder_minutes' => (int) ( $row['reminder_minutes'] ?: 5 ),
                );

                if ( tomatito_alarma_suena_el_dia( $row, $hoy ) ) {
                    // ¿Ya se detuvo la ocurrencia de HOY? Se compara el instante en
                    // que se detuvo con la hora de hoy de esta alarma (zona del sitio).
                    $ocurrencia = new DateTimeImmutable( $hoy->format( 'Y-m-d' ) . ' ' . $row['time'], $tz );
                    $detenida   = isset( $detenidas[ $item['id'] ] )
                        && (int) $detenidas[ $item['id'] ] >= $ocurrencia->getTimestamp();

                    if ( $ocurrencia > $ahora ) {
                        $faltan[]  = $item + array( 'detenida' => $detenida );
                    } else {
                        $pasadas[] = $item + array( 'detenida' => $detenida );
                        // Sonando todavía: al detenerla se quita, no hay "siguiente vez".
                        if ( $row['repeat_mode'] === 'none' && ! $detenida ) continue;
                    }
                }

                $siguiente = tomatito_alarma_siguiente( $row, $ahora );
                if ( $siguiente ) {
                    $proximas[] = $item + array(
                        'date'      => $siguiente->format( 'Y-m-d' ),
                        'day_label' => tomatito_alarma_format_dia( $siguiente, $hoy ),
                        'orden'     => $siguiente->getTimestamp(),
                    );
                }
            }

            // Las que se quitaron hoy: los demás dispositivos cierran su aviso.
            foreach ( tomatito_alarmas_quitadas_hoy( $user_id ) as $id => $quitada ) {
                $pasadas[] = array(
                    'id'               => (int) $id,
                    'name'             => $quitada['name'],
                    'time'             => $quitada['time'],
                    'sound'            => 'default',
                    'reminder_minutes' => 5,
                    'detenida'         => true,
                );
            }

            usort( $proximas, function ( $a, $b ) {
                return $a['orden'] <=> $b['orden'];
            } );

            return array(
                'success'  => true,
                // Para hacerlas sonar: web, iPhone y reloj miran solo la hora, así que
                // aquí van únicamente las de HOY. Las que ya llegaron a su hora van
                // todas: con un límite, al tener 4 o más la que tocaba se quedaba fuera.
                'data'     => array_merge( array_slice( $faltan, 0, 3 ), $pasadas ),
                // Para mostrar "Próximas alarmas": las 3 siguientes, con su día.
                'proximas' => array_slice( $proximas, 0, 3 ),
            );
        },
    ));

});

/** "Días concretos" sin ningún día marcado: no sonaría nunca. */
function tomatito_alarma_sin_dias( $datos ) {
    if ( ( $datos['repeat_mode'] ?? 'none' ) !== 'custom' ) return false;
    foreach ( array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ) as $dia ) {
        if ( ! empty( $datos[ $dia ] ) ) return false;
    }
    return true;
}

/**
 * ¿Suena esta alarma ese día? Mira la vigencia (fecha de inicio y límite) y la
 * repetición. 'none' (Sin repetición) suena cuando llega su hora hasta que
 * alguien la detiene, y entonces se quita de la lista.
 */
function tomatito_alarma_suena_el_dia( $row, DateTimeImmutable $dia ) {
    $fecha = $dia->format( 'Y-m-d' );
    if ( ! empty( $row['start_date'] ) && $fecha < $row['start_date'] ) return false;
    if ( ! empty( $row['end_date'] )   && $fecha > $row['end_date'] )   return false;

    $n = (int) $dia->format( 'N' ); // 1 = lunes … 7 = domingo
    if ( $row['repeat_mode'] === 'weekdays' ) return $n <= 5;
    if ( $row['repeat_mode'] === 'custom' ) {
        $claves = array( 1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun' );
        return ! empty( $row[ $claves[ $n ] ] );
    }
    return true;
}

/** La siguiente vez que suena después de $ahora, o null si ya no va a sonar. */
function tomatito_alarma_siguiente( $row, DateTimeImmutable $ahora ) {
    $dia = $ahora->setTime( 0, 0 );
    if ( ! empty( $row['start_date'] ) && $row['start_date'] > $dia->format( 'Y-m-d' ) ) {
        $dia = new DateTimeImmutable( $row['start_date'], $ahora->getTimezone() );
    }
    // Hoy y los 7 días siguientes: cubre cualquier combinación de días de la semana.
    for ( $i = 0; $i <= 7; $i++ ) {
        $candidato = $dia->modify( "+$i day" );
        if ( ! tomatito_alarma_suena_el_dia( $row, $candidato ) ) continue;
        $momento = new DateTimeImmutable( $candidato->format( 'Y-m-d' ) . ' ' . $row['time'], $ahora->getTimezone() );
        if ( $momento > $ahora ) return $momento;
    }
    return null;
}

/** "Hoy", "Mañana", el día de la semana o, si falta más de una semana, la fecha. */
function tomatito_alarma_format_dia( DateTimeImmutable $momento, DateTimeImmutable $hoy ) {
    $faltan = (int) $hoy->diff( $momento->setTime( 0, 0 ) )->format( '%r%a' );
    if ( $faltan === 0 ) return 'Hoy';
    if ( $faltan === 1 ) return 'Mañana';
    if ( $faltan > 7 )   return $momento->format( 'd/m' );
    $dias = array( 1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo' );
    return $dias[ (int) $momento->format( 'N' ) ];
}

/**
 * ¿Llegó su hora después de $marca (la última vez que se detuvo, creó, editó o
 * activó)? Mira hoy y, si hoy aún no es la hora, ayer: una de las 23:58 puede
 * detenerse pasada la medianoche.
 */
function tomatito_alarma_esta_sonando( $row, $marca ) {
    if ( (int) $row['is_active'] !== 1 ) return false;
    $ahora = new DateTimeImmutable( 'now', wp_timezone() );
    $hora  = new DateTimeImmutable( $ahora->format( 'Y-m-d' ) . ' ' . $row['time'], wp_timezone() );
    if ( $hora > $ahora ) $hora = $hora->modify( '-1 day' );
    return tomatito_alarma_suena_el_dia( $row, $hora ) && $hora->getTimestamp() > $marca;
}

/** Las alarmas quitadas (detenidas para siempre, borradas o desactivadas) hoy. */
function tomatito_alarmas_quitadas_hoy( $user_id ) {
    $quitadas = get_user_meta( $user_id, 'tomatito_alarmas_quitadas', true );
    $hoy      = wp_date( 'Y-m-d' );
    return array_filter( is_array( $quitadas ) ? $quitadas : array(), function ( $q ) use ( $hoy ) {
        return $q['dia'] === $hoy;
    } );
}

/**
 * Una alarma que deja de estar activa puede estar sonando en otro dispositivo:
 * se apunta el resto del día para que /alarmas/upcoming la mande como 'detenida'
 * y allí también se calle y se cierre el aviso.
 */
function tomatito_alarma_callar( $user_id, $row ) {
    $hhmm = substr( $row['time'], 0, 5 );
    if ( $hhmm > wp_date( 'H:i' ) ) return; // hoy aún no ha sonado
    $quitadas = tomatito_alarmas_quitadas_hoy( $user_id );
    $quitadas[ (int) $row['id'] ] = array( 'name' => $row['name'], 'time' => $hhmm, 'dia' => wp_date( 'Y-m-d' ) );
    update_user_meta( $user_id, 'tomatito_alarmas_quitadas', $quitadas );
}

/**
 * Al crear, editar o activar una alarma cuenta desde ese momento: si su hora de
 * hoy ya pasó, hoy no suena y sonará el siguiente día que le toque. Sin esto,
 * una alarma para mañana a las 7:30 creada a las 10:00 sonaba al momento.
 */
function tomatito_alarma_saltar_hoy( $user_id, $row ) {
    $map = get_user_meta( $user_id, 'tomatito_alarmas_detenidas', true );
    if ( ! is_array( $map ) ) $map = array();
    $map[ (int) $row['id'] ] = time();
    update_user_meta( $user_id, 'tomatito_alarmas_detenidas', $map );
}

function tomatito_alarma_format_time( $time ) {
    $hhmm = substr( $time, 0, 5 );
    $hour = (int) substr( $time, 0, 2 );

    if ( $hour >= 5 && $hour < 12 ) {
        $context = 'mañana';
    } elseif ( $hour >= 12 && $hour < 14 ) {
        $context = 'mediodía';
    } elseif ( $hour >= 14 && $hour < 19 ) {
        $context = 'tarde';
    } elseif ( $hour >= 19 && $hour < 22 ) {
        $context = 'noche';
    } else {
        $context = 'madrugada';
    }

    return "A las $hhmm ($context)";
}

function tomatito_alarma_format_repeat( $row ) {
    if ( $row['repeat_mode'] === 'none' )     return 'Sin repetición';
    if ( $row['repeat_mode'] === 'daily' )    return 'Diariamente';
    if ( $row['repeat_mode'] === 'weekdays' ) return 'Lunes a Viernes';

    if ( $row['repeat_mode'] === 'custom' ) {
        $days       = array();
        $day_labels = array(
            'mon' => 'L', 'tue' => 'M', 'wed' => 'X',
            'thu' => 'J', 'fri' => 'V', 'sat' => 'S', 'sun' => 'D',
        );

        foreach ( $day_labels as $key => $label ) {
            if ( $row[$key] ) $days[] = $label;
        }

        return empty( $days ) ? 'Sin días elegidos' : implode( ', ', $days );
    }

    return 'Sin repetición';
}
