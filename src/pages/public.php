<?php
declare(strict_types=1);

// Precio 0 = no publicado: nunca mostrar $0 como si fuera gratis.
function price_label(int $cents, bool $from = false): string
{
    return $cents > 0 ? ($from ? 'desde ' : '') . money($cents) : 'Precio a consultar';
}

function tenant_by_slug(string $slug): ?array
{
    return one("SELECT * FROM tenants WHERE slug = ? AND status = 'active'", [$slug]);
}

function page_public_booking(string $slug): void
{
    $tenant = tenant_by_slug($slug);
    if (!$tenant) {
        $any = one('SELECT * FROM tenants WHERE slug = ?', [$slug]);
        if ($any) {
            http_response_code(503);
            layout('Reservas pausadas', '<div class="card"><h1>' . e($any['name']) . '</h1>'
                . '<p>Las reservas online están pausadas por el momento. '
                . 'Comunicate directamente con el salón.</p></div>', null, true);
            return;
        }
        http_response_code(404); layout('No encontrado', '<div class="card"><h1>Salón no encontrado</h1></div>'); return;
    }
    $tenantId = (int)$tenant['id'];
    care_expire_pending_deposits($tenantId);
    $settings = salon_settings($tenantId);
    $window = (int)$settings['booking_window_days'];
    $offset = (isset($_GET['semana']) && (int)$settings['allow_next_week'] === 1) ? $window : 0;

    $categories = all('SELECT * FROM categories WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);
    $services = all('SELECT * FROM services WHERE tenant_id = ? AND active = 1 ORDER BY sort, name', [$tenantId]);
    $selected = array_values(array_unique(array_map('intval', $_GET['servicios'] ?? [])));
    $validIds = array_map(fn($s) => (int)$s['id'], $services);
    $selected = array_values(array_intersect($selected, $validIds));
    $preferred = (int)($_GET['profesional'] ?? 0) ?: null;
    $slotParam = (string)($_GET['slot'] ?? '');

    // Reserva en 3 pasos, front nuevo aprobado por Leonel (2026-12-23):
    // diseño del ZIP adaptado a datos reales, CSS propio sin CDN.
    // Links viejos con ?servicios[]= caen en el paso 2.
    $paso = (int)($_GET['paso'] ?? ($selected ? 2 : 1));
    $paso = max(1, min(3, $paso));
    if ($paso > 1 && !$selected) $paso = 1;
    if ($paso === 3 && $slotParam === '') $paso = 2;

    $qs = fn(array $extra) => '/r/' . $slug . '?' . http_build_query(array_merge(
        ['servicios' => $selected, 'profesional' => $preferred ?? 0], $extra));

    $isStaging = config()['app_env'] !== 'production';
    $body = '<div class="bk-shell"><header class="bk-topbar"><div class="bk-topbar-row"><div>'
        . '<div class="bk-eyebrow">Reserva pública</div>'
        . '<h1 class="bk-title">' . e($tenant['name']) . '</h1>'
        . '<p class="bk-sub">Reservá tu turno en 3 pasos</p></div>'
        . ($isStaging ? '<span class="bk-env">STAGING</span>' : '')
        . '</div><nav class="bk-stepper" aria-label="Pasos de la reserva">';
    foreach (['Servicio', 'Horario', 'Tus datos'] as $i => $label) {
        $n = $i + 1;
        $cls = $n === $paso ? ' active' : ($n < $paso ? ' done' : '');
        $inner = '<span class="bk-step-num">' . ($n < $paso ? '✓' : $n) . '</span><span>' . $label . '</span>';
        $canGo = $n === 1 || ($n === 2 && $selected) || ($n === 3 && $selected && $slotParam !== '');
        $body .= $canGo && $n !== $paso
            ? '<a class="bk-step' . $cls . '" href="' . e($qs(['paso' => $n] + ($slotParam !== '' ? ['slot' => $slotParam] : []))) . '">' . $inner . '</a>'
            : '<span class="bk-step' . $cls . '">' . $inner . '</span>';
    }
    $body .= '</nav></header><div class="bk-main">';

    if ($paso === 1) {
        $catsWithServices = array_filter($categories, fn($c) =>
            array_filter($services, fn($s) => (int)$s['category_id'] === (int)$c['id']));
        if (count($catsWithServices) > 1) {
            $body .= '<div class="bk-tabs-wrap"><div class="bk-tabs" role="tablist" aria-label="Categorías">'
                . '<button type="button" class="bk-tab active" data-cat-filter="0">Todos</button>';
            foreach ($catsWithServices as $cat) {
                $body .= '<button type="button" class="bk-tab" data-cat-filter="' . (int)$cat['id'] . '">'
                    . e($cat['name']) . '</button>';
            }
            $body .= '<span class="bk-tab-indicator" aria-hidden="true"></span></div></div>';
        }
        $body .= '<div class="bk-heading"><h2>Elegí tu servicio</h2><span>Podés sumar más de uno</span></div>'
            . '<form method="get" action="/r/' . e($slug) . '" id="paso1">'
            . '<input type="hidden" name="paso" value="2"><div class="bk-service-list">';
        $modals = '';
        foreach ($categories as $cat) {
            $catServices = array_filter($services, fn($s) => (int)$s['category_id'] === (int)$cat['id']);
            if (!$catServices) continue;
            foreach ($catServices as $s) {
                $rev = catalog_reviews_for_service($tenantId, (int)$s['id']);
                $photos = catalog_photos_for_service($tenantId, (int)$s['id']);
                $hasWorks = $photos || $rev['count'] > 0;
                $isIllustrative = $s['image_path'] && str_contains($s['image_path'], '/ilustrativas/');
                $thumb = $s['image_path']
                    ? '<img src="' . e($s['image_path']) . '" alt="'
                        . e(($isIllustrative ? 'Imagen ilustrativa de ' : 'Foto de ') . $s['name']) . '" loading="lazy">'
                        . ($isIllustrative ? '<span class="bk-illustrative">Ilustrativa</span>' : '')
                    : '<span class="bk-monogram">' . e(mb_substr($s['name'], 0, 1)) . '</span>';
                $stars = $rev['count'] > 0
                    ? '<span class="bk-stars">★ ' . number_format($rev['avg'], 1, ',', '.')
                        . ' (' . $rev['count'] . ')</span>' : '';
                $body .= '<div class="bk-card" data-cat-section="' . (int)$cat['id'] . '">'
                    . '<label class="bk-pick">'
                    . '<input type="checkbox" name="servicios[]" value="' . (int)$s['id'] . '"'
                    . ' data-price="' . (int)$s['price_cents'] . '"'
                    . ' data-duration="' . (int)$s['duration_min'] . '"'
                    . (in_array((int)$s['id'], $selected, true) ? ' checked' : '') . '>'
                    . '<span class="bk-thumb">' . $thumb
                    . ($hasWorks
                        ? '<button type="button" class="bk-gallery-chip" data-open-sheet="'
                            . (int)$s['id'] . '">Ver trabajos</button>' : '')
                    . '</span>'
                    . '<span class="bk-body"><strong class="bk-name">' . e($s['name']) . '</strong>'
                    . '<span class="bk-meta">' . (int)$s['duration_min'] . ' min · ' . e($cat['name'])
                    . $stars . '</span>'
                    . '<span class="bk-price' . ((int)$s['price_cents'] > 0 ? '' : ' consult') . '">'
                    . price_label((int)$s['price_cents'], (bool)$s['price_from']) . '</span></span>'
                    . '<span class="bk-check" aria-hidden="true">✓</span></label></div>';
                $modals .= catalog_service_html($tenantId, $s);
            }
        }
        if (!$services) {
            $body .= '<div class="card"><p>Este salón todavía no cargó servicios para reservar online.</p></div>';
        }
        $body .= '</div><div class="bk-bar"><div class="bk-bar-meta">'
            . '<div class="bk-bar-total" id="total-paso1">$0</div>'
            . '<div class="bk-bar-sub" id="sub-paso1">Elegí al menos 1 servicio</div></div>'
            . '<button class="bk-btn" type="submit" id="continuar1">Continuar</button></div></form>'
            . $modals
            . '<script>(function(){'
            . 'var form=document.getElementById("paso1"),total=document.getElementById("total-paso1"),'
            . 'sub=document.getElementById("sub-paso1"),btn=document.getElementById("continuar1");'
            . 'function fmt(c){return "$"+Math.round(c/100).toLocaleString("es-AR")}'
            . 'function upd(){var sel=form.querySelectorAll("input[name=\'servicios[]\']:checked"),sum=0,dur=0,consultar=false;'
            . 'sel.forEach(function(i){var p=+i.dataset.price;if(p>0)sum+=p;else consultar=true;dur+=+i.dataset.duration});'
            . 'btn.disabled=sel.length===0;'
            . 'total.textContent=sel.length===0?"$0":(consultar?(sum>0?fmt(sum)+"+":"A consultar"):fmt(sum));'
            . 'sub.textContent=sel.length===0?"Elegí al menos 1 servicio":'
            . 'sel.length+(sel.length===1?" servicio":" servicios")+" · "+dur+" min";}'
            . 'form.addEventListener("change",upd);upd();'
            . 'var tabs=document.querySelector(".bk-tabs"),ind=document.querySelector(".bk-tab-indicator");'
            . 'function moveInd(){var a=document.querySelector(".bk-tab.active");'
            . 'if(a&&ind){ind.style.width=a.offsetWidth+"px";ind.style.transform="translateX("+a.offsetLeft+"px)";}}'
            . 'document.querySelectorAll("[data-cat-filter]").forEach(function(chip){'
            . 'chip.addEventListener("click",function(){'
            . 'document.querySelectorAll("[data-cat-filter]").forEach(function(c){c.classList.remove("active")});'
            . 'chip.classList.add("active");moveInd();var id=chip.dataset.catFilter;'
            . 'document.querySelectorAll("[data-cat-section]").forEach(function(card){'
            . 'card.style.display=(id==="0"||card.dataset.catSection===id)?"":"none"});});});'
            . 'moveInd();window.addEventListener("resize",moveInd);'
            . 'document.querySelectorAll("[data-open-sheet]").forEach(function(b){'
            . 'b.addEventListener("click",function(ev){ev.preventDefault();ev.stopPropagation();'
            . 'var m=document.getElementById("catalogo-"+b.dataset.openSheet);'
            . 'if(m){m.classList.add("open");document.body.style.overflow="hidden";}});});'
            . 'document.querySelectorAll(".bk-sheet-backdrop").forEach(function(m){'
            . 'm.addEventListener("click",function(ev){if(ev.target===m||ev.target.closest("[data-close-sheet]"))'
            . '{m.classList.remove("open");document.body.style.overflow="";}});'
            . 'm.querySelectorAll("[data-sheet-tab]").forEach(function(t){'
            . 't.addEventListener("click",function(){'
            . 'm.querySelectorAll("[data-sheet-tab]").forEach(function(x){x.classList.toggle("active",x===t)});'
            . 'm.querySelectorAll("[data-sheet-panel]").forEach(function(p){'
            . 'p.style.display=p.dataset.sheetPanel===t.dataset.sheetTab?"":"none";});});});});'
            . '})();</script>';
        layout('Reservar · ' . $tenant['name'], $body . '</div></div>', null, true);
        return;
    }

    $chosenServices = services_by_ids($tenantId, $selected);
    $total = array_sum(array_map(fn($s) => (int)$s['price_cents'], $chosenServices));
    $summaryNames = implode(' + ', array_map(fn($s) => $s['name'], $chosenServices));
    $totalDuration = array_sum(array_map(fn($s) => (int)$s['duration_min'], $chosenServices));

    if ($paso === 2) {
        $body .= '<p><a class="volver" href="' . e($qs(['paso' => 1])) . '">← Cambiar servicio</a></p>'
            . '<div class="bk-heading"><h2>Día y horario</h2><span>' . $window . ' días</span></div>'
            . '<p class="resumen-corto"><strong>' . e($summaryNames) . '</strong> · '
            . price_label($total) . ' · ' . $totalDuration . ' min</p>';
        $pros = professionals_for_services($tenantId, $selected);
        if (!$pros) {
            $body .= '<div class="card"><p class="flash error">Ninguna profesional hace esa combinación. '
                . 'Elegí un solo servicio.</p></div>';
            layout('Reservar · ' . $tenant['name'], $body . '</div></div>', null, true);
            return;
        }
        $slots = available_slots($tenantId, $selected, $preferred, $window, $offset);
        if (!$slots) {
            $body .= '<div class="bk-waitlist"><h3>Sin huecos en los próximos ' . $window . ' días</h3>'
                . '<p>Anotate en lista de espera y si se libera un hueco compatible te lo ofrecemos por 30 minutos.</p>';
            if ((int)$settings['allow_next_week'] === 1 && $offset === 0) {
                $body .= '<p><a class="btn secondary" href="' . e($qs(['paso' => 2, 'semana' => 1]))
                    . '">Ver semana siguiente</a></p>';
            }
            $body .= '<form method="post" action="/r/' . e($slug) . '/espera">' . csrf_field();
            foreach ($selected as $sid) {
                $body .= '<input type="hidden" name="servicios[]" value="' . (int)$sid . '">';
            }
            $body .= '<input type="hidden" name="professional_id" value="' . (int)($preferred ?? 0) . '">'
                . '<label>Tu nombre<input name="name" required></label>'
                . '<label>Tu teléfono (WhatsApp)<input name="phone" required></label>'
                . '<label>Días que podés</label><div class="row">';
            foreach ([1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb'] as $d => $label) {
                $body .= '<label class="check"><input type="checkbox" name="weekdays[]" value="' . $d . '"> ' . $label . '</label>';
            }
            $body .= '</div><div class="row">'
                . '<label>Desde hora<input type="time" name="time_from"></label>'
                . '<label>Hasta hora<input type="time" name="time_to"></label></div>'
                . '<label class="check"><input type="checkbox" name="whatsapp" value="1"> '
                . 'Avisame por WhatsApp si se libera un hueco. Puedo responder BAJA.</label>'
                . '<p><button class="btn block" type="submit">Anotarme en lista de espera</button></p></form></div>';
            layout('Reservar · ' . $tenant['name'], $body . '</div></div>', null, true);
            return;
        }
        $nearest = $slots[0];
        if ($preferred) {
            $alt = available_slots($tenantId, $selected, null, $window, $offset);
            if ($alt && $alt[0]['starts_at'] < $nearest['starts_at']) {
                $body .= '<p class="muted">Antes hay lugar con ' . e($alt[0]['professional_name'])
                    . ' el ' . e(fmt_dt($alt[0]['starts_at'])) . ', solo si querés cambiar.</p>';
            }
        }
        if (count($pros) > 1) {
            $body .= '<form method="get" action="/r/' . e($slug) . '" class="bk-pro-card">'
                . '<input type="hidden" name="paso" value="2">';
            foreach ($selected as $sid) $body .= '<input type="hidden" name="servicios[]" value="' . $sid . '">';
            if ($offset) $body .= '<input type="hidden" name="semana" value="1">';
            $body .= '<span class="bk-pro-title">Profesional</span><div class="bk-pro-pills">'
                . '<label class="bk-pro-pill"><input type="radio" name="profesional" value="0"'
                . (!$preferred ? ' checked' : '') . ' onchange="this.form.submit()">'
                . 'Primera disponible</label>';
            foreach ($pros as $p) {
                $body .= '<label class="bk-pro-pill"><input type="radio" name="profesional" value="'
                    . (int)$p['id'] . '"' . ($preferred === (int)$p['id'] ? ' checked' : '')
                    . ' onchange="this.form.submit()"> ' . e($p['name'])
                    . ($p['specialty_public'] ? ' · ' . e($p['specialty_public']) : '') . '</label>';
            }
            $body .= '</div><noscript><p><button class="btn secondary" type="submit">Ver horarios</button></p></noscript></form>';
        }
        // Grilla de días de la ventana real + slots por día (filtro en el cliente).
        $byDay = [];
        foreach ($slots as $slot) {
            $byDay[date('Y-m-d', strtotime($slot['starts_at']))][] = $slot;
        }
        $dayNames = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
        $nearestDay = date('Y-m-d', strtotime($nearest['starts_at']));
        $body .= '<form method="get" action="/r/' . e($slug) . '" id="paso2">'
            . '<input type="hidden" name="paso" value="3">'
            . '<input type="hidden" name="profesional" value="' . (int)($preferred ?? 0) . '">';
        foreach ($selected as $sid) $body .= '<input type="hidden" name="servicios[]" value="' . $sid . '">';
        if ($offset) $body .= '<input type="hidden" name="semana" value="1">';
        $body .= '<div class="bk-days" role="group" aria-label="Días de la ventana">';
        for ($i = 0; $i < $window; $i++) {
            $d = date('Y-m-d', strtotime('today +' . ($offset + $i) . ' days'));
            $has = !empty($byDay[$d]);
            $body .= '<button type="button" class="bk-day' . ($d === $nearestDay ? ' active' : '')
                . ($has ? '' : ' sin-huecos') . '" data-day="' . $d . '">'
                . '<span class="bk-day-name">' . ($i === 0 && $offset === 0 ? 'Hoy' : $dayNames[(int)date('w', strtotime($d))]) . '</span>'
                . '<span class="bk-day-num">' . date('d', strtotime($d)) . '</span>'
                . '<span class="bk-day-dot"></span></button>';
        }
        $body .= '</div>';
        $nearestValue = $nearest['starts_at'] . '|' . $nearest['professional_id'];
        $body .= '<div data-day-group="' . $nearestDay . '">'
            . '<label class="bk-featured"><input type="radio" name="slot" value="' . e($nearestValue) . '" checked>'
            . '<span><span class="bk-featured-label">Horario más cercano</span>'
            . '<strong>' . e(fmt_dt($nearest['starts_at'])) . '</strong>'
            . '<span class="bk-featured-pro">con ' . e($nearest['professional_name']) . '</span></span>'
            . '<span class="bk-featured-cta">Elegir</span></label></div>';
        foreach ($byDay as $day => $daySlots) {
            $rest = $day === $nearestDay ? array_slice($daySlots, 1) : $daySlots;
            $body .= '<div data-day-group="' . $day . '"'
                . ($day === $nearestDay ? '' : ' style="display:none"') . '>';
            if ($rest) {
                $morning = array_filter($rest, fn($s) => (int)date('H', strtotime($s['starts_at'])) < 13);
                $afternoon = array_filter($rest, fn($s) => (int)date('H', strtotime($s['starts_at'])) >= 13);
                foreach (['Mañana' => $morning, 'Tarde' => $afternoon] as $label => $group) {
                    if (!$group) continue;
                    $body .= '<div class="bk-slot-title">' . $label . '</div><div class="bk-slots">';
                    foreach (array_slice($group, 0, 24) as $slot) {
                        $value = $slot['starts_at'] . '|' . $slot['professional_id'];
                        $body .= '<label class="bk-slot"><input type="radio" name="slot" value="' . e($value) . '">'
                            . date('H:i', strtotime($slot['starts_at']))
                            . (count($pros) > 1 ? '<span class="muted"> ' . e($slot['professional_name']) . '</span>' : '')
                            . '</label>';
                    }
                    $body .= '</div>';
                }
            }
            $body .= '</div>';
        }
        $body .= '<p class="muted" id="sin-huecos-dia" style="display:none">Sin huecos este día. Probá otro día de la ventana.</p>'
            . '<div class="bk-bar"><div class="bk-bar-meta">'
            . '<div class="bk-bar-total" id="total-paso2">' . e(fmt_dt($nearest['starts_at'])) . '</div>'
            . '<div class="bk-bar-sub">' . e($summaryNames) . '</div></div>'
            . '<button class="bk-btn" type="submit">Continuar</button></div></form>'
            . '<script>(function(){var t=document.getElementById("total-paso2"),form=document.getElementById("paso2");'
            . 'function show(v){var p=v.split("|")[0].split(" "),d=p[0].split("-");'
            . 't.textContent=d[2]+"/"+d[1]+" · "+p[1].slice(0,5);}'
            . 'form.addEventListener("change",function(ev){if(ev.target.name==="slot")show(ev.target.value);});'
            . 'document.querySelectorAll("[data-day]").forEach(function(btn){'
            . 'btn.addEventListener("click",function(){'
            . 'document.querySelectorAll("[data-day]").forEach(function(b){b.classList.toggle("active",b===btn)});'
            . 'var day=btn.dataset.day,any=false,first=null;'
            . 'document.querySelectorAll("[data-day-group]").forEach(function(g){'
            . 'var on=g.dataset.dayGroup===day;g.style.display=on?"":"none";'
            . 'if(on){var r=g.querySelector("input[name=slot]");if(r&&!first)first=r;any=true;}});'
            . 'document.getElementById("sin-huecos-dia").style.display=any?"none":"";'
            . 'if(first){first.checked=true;show(first.value);}});});'
            . '})();</script>';
        layout('Reservar · ' . $tenant['name'], $body . '</div></div>', null, true);
        return;
    }

    // Paso 3: datos y confirmar.
    [$start, $pid] = array_pad(explode('|', $slotParam), 2, '0');
    $pid = (int)$pid;
    $pro = one('SELECT * FROM professionals WHERE id = ? AND tenant_id = ? AND active = 1', [$pid, $tenantId]);
    if (!$pro || strtotime($start) === false) {
        redirect($qs(['paso' => 2]));
    }
    $calc = total_block_minutes($tenantId, $chosenServices, $pid);
    $body .= '<p><a class="volver" href="' . e($qs(['paso' => 2, 'slot' => $slotParam])) . '">← Cambiar horario</a></p>'
        . '<div class="bk-heading"><h2>Tus datos</h2><span>Último paso</span></div>'
        . '<div class="bk-summary">'
        . '<div class="bk-summary-row"><span>Servicios</span><strong>' . e($summaryNames) . '</strong></div>'
        . '<div class="bk-summary-row"><span>Fecha y hora</span><strong>' . e(fmt_dt($start)) . '</strong></div>'
        . '<div class="bk-summary-row"><span>Profesional</span><strong>' . e($pro['name']) . '</strong></div>'
        . '<div class="bk-summary-row"><span>Duración</span><strong>' . $totalDuration . ' min</strong></div>'
        . '<div class="bk-summary-row total"><span>Total</span><strong>' . price_label($total) . '</strong></div>'
        . '<div class="bk-policy">'
        . ($total > 0
            ? ($calc['deposit_cents'] > 0
                ? 'Seña ' . money($calc['deposit_cents']) . ' (se paga al salón; en algunos casos puede pedirse el 100%).'
                : 'Sin seña online.')
            : 'El salón confirma el precio antes del turno, sin cobro online.')
        . ' Cancelás hasta ' . (int)$settings['cancel_hours'] . ' h antes.</div></div>'
        . '<form method="post" action="/r/' . e($slug) . '/reservar">' . csrf_field();
    foreach ($selected as $sid) $body .= '<input type="hidden" name="servicios[]" value="' . $sid . '">';
    $body .= '<input type="hidden" name="slot" value="' . e($slotParam) . '">'
        . '<div class="bk-form-card">'
        . '<label class="bk-field">Tu nombre<input name="name" required autocomplete="name" placeholder="Ej: Valentina Gómez"></label>'
        . '<label class="bk-field">Tu teléfono (WhatsApp)<input name="phone" required autocomplete="tel" inputmode="tel" placeholder="11 2345 6789"></label>'
        . '<div class="policy">' . e($settings['policy_text'] ?? '') . '</div>'
        . '<label class="check"><input type="checkbox" name="policy" value="1" required> '
        . 'Acepto la política de seña y cancelación.</label>'
        . '<p class="muted">Si tenés crédito a favor, lo ves y lo aplicás desde tu '
        . 'link seguro después de reservar. Por seguridad no se aplica solo '
        . 'con tu número de teléfono.</p>'
        . '<label class="check"><input type="checkbox" name="whatsapp" value="1"> '
        . 'Quiero recibir confirmación y recordatorios de mi turno por WhatsApp. '
        . 'Puedo darme de baja respondiendo BAJA.</label>'
        . '<label class="check"><input type="checkbox" name="whatsapp_cuidado" value="1"> '
        . 'Quiero recibir seguimiento y aviso de mantenimiento de mi servicio por WhatsApp.</label>'
        . '<label class="check"><input type="checkbox" name="whatsapp_promos" value="1"> '
        . 'Quiero recibir promociones del salón por WhatsApp.</label></div>'
        . '<div class="bk-bar"><div class="bk-bar-meta">'
        . '<div class="bk-bar-total">' . e(fmt_dt($start)) . '</div>'
        . '<div class="bk-bar-sub">' . e($summaryNames) . '</div></div>'
        . '<button class="bk-btn" type="submit">Reservar turno</button></div></form>';
    layout('Reservar · ' . $tenant['name'], $body . '</div></div>', null, true);
}

function action_public_book(string $slug): void
{
    $tenant = tenant_by_slug($slug);
    if (!$tenant) { http_response_code(404); exit('Salón no encontrado'); }
    csrf_check();
    if (empty($_POST['policy'])) {
        flash('Tenés que aceptar la política de seña y cancelación.', 'error');
        redirect('/r/' . $slug);
    }
    [$start, $pid] = array_pad(explode('|', $_POST['slot'] ?? ''), 2, '0');
    try {
        $client = find_or_create_client((int)$tenant['id'], trim($_POST['name'] ?? ''), trim($_POST['phone'] ?? ''));
        // Historial de riesgo: seña 100% sin revelar faltas/deuda. En esta rebanada
        // el turno queda pendiente de seña simulada; el % real lo aplica MercadoPago.
        [$apptId, $token] = create_appointment((int)$tenant['id'], (int)$client['id'], (int)$pid,
            array_map('intval', $_POST['servicios'] ?? []), $start, 'public', null, true);
        audit((int)$tenant['id'], null, 'public_booking', 'appointment', $apptId);
        // Rebanada 5 (fake): consentimiento WhatsApp + link de seña simulado.
        // Nada cobra ni se envía de verdad en staging.
        try {
            $waCategories = [];
            if (!empty($_POST['whatsapp'])) $waCategories[] = 'transactional';
            if (!empty($_POST['whatsapp_cuidado'])) $waCategories[] = 'care';
            if (!empty($_POST['whatsapp_promos'])) $waCategories[] = 'marketing';
            if ($waCategories) {
                wa_set_opt_ins((int)$tenant['id'], (int)$client['id'], trim($_POST['phone'] ?? ''),
                    $waCategories, 'reserva_publica');
            }
            $appt = one('SELECT * FROM appointments WHERE id = ?', [$apptId]);
            // Crédito: nunca se aplica por solo tipear un teléfono. La clienta
            // lo ve y lo aplica desde su link seguro /t/{token}.
            $depositRemaining = $appt
                ? max(0, (int)$appt['deposit_cents'] - (int)$appt['deposit_paid_cents']) : 0;
            if ($appt && $depositRemaining > 0 && $appt['status'] === 'pending_deposit') {
                $intent = mp_create_intent((int)$tenant['id'], 'deposit', $apptId, null,
                    $depositRemaining, null, 120);
                wa_enqueue_for_appointment($apptId, 'link_cobro', [
                    'detalle' => money($depositRemaining),
                    'extra' => $intent['init_point'],
                ], 'wa-deposit-link-appt-' . $apptId);
            } elseif ($appt && $appt['status'] === 'confirmed') {
                wa_enqueue_for_appointment($apptId, 'confirmacion_turno', [],
                    'wa-confirm-appt-' . $apptId);
            }
        } catch (Throwable $ex) { error_log('Integraciones reserva: ' . $ex->getMessage()); }
        redirect('/t/' . $token . '?nuevo=1');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/r/' . $slug);
    }
}

function action_public_waitlist(string $slug): void
{
    $tenant = tenant_by_slug($slug);
    if (!$tenant) { http_response_code(404); exit('Salón no encontrado'); }
    csrf_check();
    try {
        $serviceIds = array_map('intval', $_POST['servicios'] ?? []);
        if (!$serviceIds && !empty($_POST['service_id'])) $serviceIds = [(int)$_POST['service_id']];
        $entry = care_waitlist_create((int)$tenant['id'], trim($_POST['name'] ?? ''),
            trim($_POST['phone'] ?? ''), $serviceIds,
            (int)($_POST['professional_id'] ?? 0) ?: null,
            ['weekdays' => $_POST['weekdays'] ?? [], 'time_from' => $_POST['time_from'] ?? '',
             'time_to' => $_POST['time_to'] ?? ''],
            'public', null);
        if (!empty($_POST['whatsapp'])) {
            try { wa_set_opt_in((int)$tenant['id'], $entry['client_id'] ? (int)$entry['client_id'] : null,
                trim($_POST['phone'] ?? ''), true, 'lista_espera_publica'); }
            catch (Throwable $ex) { error_log('WA espera: ' . $ex->getMessage()); }
        }
        flash('Quedaste en lista de espera. Si se libera un hueco compatible, te lo ofrecemos por 30 minutos.');
        redirect('/espera/' . $entry['token']);
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/r/' . $slug);
    }
}

function appointment_by_token(string $token): ?array
{
    return one('SELECT a.*, c.name AS client_name, p.name AS professional_name, t.name AS tenant_name, t.slug AS tenant_slug,
                   (SELECT GROUP_CONCAT(name_snapshot, \' + \') FROM appointment_services WHERE appointment_id = a.id) AS services_label
                FROM appointments a
                JOIN clients c ON c.id = a.client_id
                JOIN professionals p ON p.id = a.professional_id
                JOIN tenants t ON t.id = a.tenant_id
                WHERE a.public_token_hash = ?', [hash('sha256', $token)]);
}

function page_public_appointment(string $token): void
{
    $a = appointment_by_token($token);
    if (!$a) {
        http_response_code(404);
        layout('Turno no encontrado', '<div class="card"><h1>Este link no es válido</h1>'
            . '<p>Revisá el link que te mandó el salón.</p></div>', null, true);
        return;
    }
    $body = page_title(isset($_GET['nuevo']) ? '¡Turno reservado!' : 'Tu turno', $a['tenant_name']);
    $body .= '<div class="card">'
        . '<p><strong>' . e(fmt_dt($a['starts_at'])) . '</strong> con ' . e($a['professional_name']) . '</p>'
        . '<p>' . e($a['services_label'] ?? '') . ' · ' . e($a['client_name']) . '</p>'
        . '<p>Total ' . price_label((int)$a['total_cents'])
        . ((int)$a['deposit_cents'] > 0 ? ' · seña ' . money((int)$a['deposit_cents']) : ' · sin seña online') . '</p>'
        . '<p>Estado: <span class="badge">' . e(status_label($a['status'])) . '</span></p>';
    if ($a['status'] === 'pending_deposit') {
        $intent = one("SELECT * FROM mp_payment_intents WHERE appointment_id = ? AND kind = 'deposit'
                       AND status = 'pending' ORDER BY id DESC LIMIT 1", [$a['id']]);
        $body .= '<p class="muted">La seña se paga al salón por MercadoPago. '
            . 'En este staging el link es simulado y no cobra.</p>';
        if ($intent) {
            $body .= '<p><a class="btn gold block" href="' . e($intent['init_point']) . '">'
                . 'Pagar seña ' . money((int)$intent['amount_cents']) . ' (simulado)</a></p>';
        }
    }
    $body .= '</div>';
    $body .= catalog_token_section_html($a, $token);
    // Crédito propio: solo el de esta clienta, con origen y vencimiento.
    $credit = client_credit_summary((int)$a['tenant_id'], (int)$a['client_id']);
    $body .= credit_summary_html($credit, true);
    if ($credit['balance_cents'] > 0 && $a['status'] === 'pending_deposit'
        && (int)$a['deposit_paid_cents'] < (int)$a['deposit_cents']) {
        $body .= '<form class="card" method="post" action="/t/' . e($token) . '/credito">' . csrf_field()
            . '<p>Podés usar tu crédito para esta seña ahora.</p>'
            . '<button class="btn gold block" type="submit">Usar mi crédito para la seña</button></form>';
    }
    // Consentimiento de la propia clienta desde su link seguro.
    $body .= '<div class="card"><h2>Consentimiento</h2>'
        . '<p class="muted">Podés aceptar o rechazar cada texto. Queda registrado con versión, fecha y hora.</p>';
    foreach (array_keys(care_consent_defaults()) as $kind) {
        $template = care_active_template((int)$a['tenant_id'], $kind);
        $latest = care_latest_consent((int)$a['tenant_id'], (int)$a['client_id'], $kind);
        $body .= '<p><strong>' . e(care_consent_label($kind)) . ':</strong> '
            . e(care_consent_status_label($latest, $template)) . '</p>'
            . '<details><summary>Leer texto v' . (int)$template['version'] . '</summary>'
            . '<p><strong>' . e($template['title']) . '</strong></p><p>' . e($template['body']) . '</p></details>'
            . '<form method="post" action="/t/' . e($token) . '/consentimiento">' . csrf_field()
            . '<input type="hidden" name="kind" value="' . e($kind) . '">';
        if ($kind === 'patch_test') {
            $body .= '<label>Prueba de parche<select name="patch_status">'
                . '<option value="accepted">La acepto</option>'
                . '<option value="rejected">La rechazo</option></select></label>';
        }
        $body .= '<div class="row">'
            . '<button class="btn secondary" name="status" value="accepted" type="submit">Acepto</button>'
            . '<button class="btn danger" name="status" value="rejected" type="submit">No acepto</button>'
            . '</div></form>';
        if ($latest && $latest['status'] === 'accepted' && empty($latest['revoked_at'])) {
            $body .= '<form method="post" action="/t/' . e($token) . '/consentimiento/revocar">'
                . csrf_field() . '<input type="hidden" name="kind" value="' . e($kind) . '">'
                . '<p><button class="btn danger" type="submit">Revocar '
                . e(care_consent_label($kind)) . '</button></p></form>';
        }
    }
    $body .= '</div>';
    if (!in_array($a['status'], ['cancelled', 'completed', 'no_show'], true)) {
        $body .= '<form class="card" method="post" action="/t/' . e($token) . '/cancelar"
            onsubmit="return confirm(\'¿Cancelar tu turno?\')">' . csrf_field()
            . '<p>¿No podés venir? Cancelá desde acá y el hueco se libera.</p>'
            . '<button class="btn danger block" type="submit">Cancelar mi turno</button></form>';
    }
    layout('Tu turno', $body, null, true);
}

function action_public_apply_credit(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        $applied = apply_credit_to_appointment($a, null, null);
        flash($applied > 0
            ? 'Crédito aplicado a tu seña: ' . money($applied) . '.'
            : 'No había crédito disponible para aplicar.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/t/' . $token);
}

function action_public_cancel(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        $cancel = cancel_appointment_with_policy((int)$a['tenant_id'], (int)$a['id'], null,
            'Cancelado por la clienta', 'client');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
        redirect('/t/' . $token);
    }
    audit((int)$a['tenant_id'], null, 'public_cancel', 'appointment', (int)$a['id'],
        ['deposit_outcome' => $cancel['outcome']]);
    try {
        wa_enqueue_for_appointment((int)$a['id'], 'cancelacion_reprogramacion', [
            'extra' => 'Si querés, reservá otro horario desde el link del salón.',
        ], 'wa-cancel-appt-' . $a['id']);
    } catch (Throwable $ex) { error_log('WA cancel: ' . $ex->getMessage()); }
    care_release_appointment_slot($a);
    flash(match ($cancel['outcome']) {
        'refunded' => 'Turno cancelado. La seña se devuelve por MercadoPago.',
        'credit' => 'Turno cancelado. La seña quedó como crédito a tu favor.',
        'forfeited' => 'Turno cancelado. Por la política aceptada, la seña se pierde.',
        default => 'Turno cancelado.',
    });
    redirect('/t/' . $token);
}


function action_public_consent(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        care_record_consent((int)$a['tenant_id'], (int)$a['client_id'], $_POST['kind'] ?? '',
            $_POST['status'] ?? '', 'public_link', (int)$a['id'],
            ($_POST['kind'] ?? '') === 'patch_test' ? ($_POST['patch_status'] ?? 'accepted') : null,
            null);
        flash('Tu decisión quedó registrada con versión, fecha y hora.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/t/' . $token);
}

function action_public_consent_revoke(string $token): void
{
    csrf_check();
    $a = appointment_by_token($token);
    if (!$a) { http_response_code(404); exit('Link no válido'); }
    try {
        care_revoke_consent((int)$a['tenant_id'], (int)$a['client_id'], $_POST['kind'] ?? '',
            'Revocado por la clienta desde su link', null, 'public_link');
        flash('Consentimiento revocado.');
    } catch (DomainException $ex) {
        flash($ex->getMessage(), 'error');
    }
    redirect('/t/' . $token);
}
