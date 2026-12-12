<?php
/* Copyright (C) 2026		Kye McIntyre
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file        designtrace/class/staffapi.class.php
 * \ingroup     designtrace
 * \brief       What the staff endpoints of the REST API need: triage queue, customer view, metrics
 *
 * Staff endpoints are called with the staff user's own Dolibarr API key: their rights apply (checked
 * by the API class) and confidential designs they cannot see are left out here.
 */

dol_include_once('/designtrace/class/designlibrary.class.php');
dol_include_once('/designtrace/class/grant.class.php');
dol_include_once('/designtrace/class/licensing.class.php');
dol_include_once('/designtrace/class/componentlink.class.php');
dol_include_once('/designtrace/class/changerequests.class.php');
dol_include_once('/designtrace/class/design.class.php');
dol_include_once('/designtrace/class/credits.class.php');

/**
 * Staff view of customer work
 */
class DesignTraceStaff
{
	/**
	 * What waits for the workshop
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	User	$user	Staff user (confidential designs they cannot see are left out)
	 * @return	array<string,mixed>	approvals (flagged revisions In review waiting for the customer), declined (revisions the customer
	 *								declined that have no newer revision yet: the workshop owes them one), ecos (open ECOs, customer
	 *								requests first, with the next action), licences (designs with active work whose licence is not
	 *								accepted), needs_update (flagged components) and counts
	 */
	public static function fetchTriage($db, $user)
	{
		$hidden = Design::getHiddenDesignIds($db, $user);
		$hiddensql = (empty($hidden) ? '' : " AND d.rowid NOT IN (".$db->sanitize(implode(',', array_map('intval', $hidden))).")");

		// Revisions waiting for the customer's approval
		$approvals = array();
		$sql = "SELECT r.rowid, r.ref, r.fk_eco, r.customer_approval, r.date_review, c.rowid as comp_id, c.ref as comp_ref, d.rowid as design_id, d.ref as design_ref, d.fk_soc, s.nom as socname";
		$sql .= " FROM ".$db->prefix()."designtrace_componentrevision as r INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = c.fk_design LEFT JOIN ".$db->prefix()."societe as s ON s.rowid = d.fk_soc";
		$sql .= " WHERE r.needs_approval = 1 AND r.status = ".((int) ComponentRevision::STATUS_INREVIEW)." AND r.customer_approval <> 1".$hiddensql;
		$sql .= " ORDER BY r.date_review ASC, r.rowid ASC";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$approvals[] = array('revision_id' => (int) $obj->rowid, 'revision_ref' => $obj->ref, 'component_id' => (int) $obj->comp_id, 'component_ref' => $obj->comp_ref,
				'design_id' => (int) $obj->design_id, 'design_ref' => $obj->design_ref, 'socid' => (int) $obj->fk_soc, 'customer' => (string) $obj->socname, 'eco_id' => (int) $obj->fk_eco,
				'state' => ((int) $obj->customer_approval === 2 ? 'changes_requested' : 'awaiting_customer'), 'in_review_since' => $db->jdate($obj->date_review));
		}

		// Open ECOs: what to do next
		$ecos = array();
		$resql = $db->query("SELECT rowid FROM ".$db->prefix()."designtrace_changeorder WHERE status IN (".ChangeOrder::STATUS_DRAFT.", ".ChangeOrder::STATUS_APPROVED.", ".ChangeOrder::STATUS_IMPLEMENTED.") ORDER BY rowid DESC");
		$ids = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$ids[] = (int) $obj->rowid;
		}
		$creditdecisions = 0;
		$next = array(ChangeOrder::STATUS_DRAFT => 'approve', ChangeOrder::STATUS_APPROVED => 'implement', ChangeOrder::STATUS_IMPLEMENTED => 'close');
		foreach ($ids as $id) {
			$eco = new ChangeOrder($db);
			if ($eco->fetch($id) <= 0 || self::isEcoHidden($db, $eco, $hidden)) {
				continue;
			}
			$info = $eco->getRequestInfo();
			$ecos[] = array('id' => (int) $eco->id, 'ref' => $eco->ref, 'summary' => (string) $eco->label, 'status' => (int) $eco->status, 'next_action' => $next[(int) $eco->status],
				'customer_request' => ((int) $info->request_type > 0), 'type' => array(0 => '', 1 => 'problem', 2 => 'change')[(int) $info->request_type], 'socid' => (int) $eco->fk_soc,
				'requested_by' => (string) $info->requested_by, 'round' => (int) $info->round, 'shareable' => ((int) $info->shareable === 1), 'ticket_id' => (int) $info->fk_ticket,
				'quote_id' => (int) $info->fk_propal, 'waiting_for_quote' => !$eco->isQuoteSettled(), 'date_creation' => (int) $eco->date_creation,
				'credit_decision' => false, 'credit' => null);
			if ((int) $eco->status === ChangeOrder::STATUS_DRAFT && ($creditctx = DesignTraceCredits::getDecisionContext($eco)) !== null && $creditctx['outcome'] === DesignTraceCredits::OUTCOME_NONE) {
				$ecos[count($ecos) - 1]['credit_decision'] = true;
				$ecos[count($ecos) - 1]['credit'] = $creditctx;
			}
			if (!empty($ecos[count($ecos) - 1]['credit_decision'])) {
				$creditdecisions++;
			}
		}
		usort($ecos, function ($a, $b) {
			return ($b['customer_request'] <=> $a['customer_request']) ?: ($a['date_creation'] <=> $b['date_creation']);
		});

		// Licences not accepted on designs with active work
		$licences = array();
		foreach (self::getCustomersWithAccess($db) as $socid) {
			$page = 0;
			do {
				$library = DesignTraceLibrary::fetchLibrary($db, $socid, array(), $page, 200);
				foreach ($library['items'] as $item) {
					if ($item['flags']['licence'] && !in_array($item['id'], $hidden, true) && !$item['archived']) {
						$licences[] = array('design_id' => $item['id'], 'design_ref' => $item['ref'], 'label' => $item['label'], 'socid' => (int) $socid);
					}
				}
				$page++;
			} while ($library['total'] > $page * 200);
		}

		$needsupdate = array();
		foreach (ComponentLink::fetchFlagged($db) as $row) {
			if (in_array((int) $row->design_id, $hidden, true) || in_array((int) $row->parent_design_id, $hidden, true)) {
				continue;
			}
			$needsupdate[] = array('link_id' => (int) $row->rowid, 'flag' => (int) $row->flag_status, 'note' => (string) $row->flag_note);
		}

		// Declined by the customer and not followed up yet (no newer revision of the component)
		$declined = array();
		// Declined with a parent (the cascade): no customer stamp of its own, so the date is the cascade's event
		// and declined_with names the declined parent
		$sql = "SELECT r.rowid, r.ref, r.fk_eco, r.customer_approval_by, c.rowid as comp_id, c.ref as comp_ref, d.rowid as design_id, d.ref as design_ref, d.fk_soc, s.nom as socname,";
		$sql .= " COALESCE(r.date_customer_approval, (SELECT MAX(a.datep) FROM ".$db->prefix()."actioncomm as a WHERE a.code = 'AC_DESIGNTRACE_REVISION_DECLINED'";
		$sql .= " AND a.elementtype = 'componentrevision@designtrace' AND a.fk_element = r.rowid)) as declined_date,";
		$sql .= " (SELECT MIN(p.ref) FROM ".$db->prefix()."designtrace_componentlink as l INNER JOIN ".$db->prefix()."designtrace_componentrevision as p ON p.rowid = l.fk_parent";
		$sql .= " WHERE l.fk_child = r.rowid AND p.status = ".((int) ComponentRevision::STATUS_DECLINED).") as declined_with";
		$sql .= " FROM ".$db->prefix()."designtrace_componentrevision as r INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = c.fk_design LEFT JOIN ".$db->prefix()."societe as s ON s.rowid = d.fk_soc";
		$sql .= " WHERE r.status = ".((int) ComponentRevision::STATUS_DECLINED).$hiddensql;
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".$db->prefix()."designtrace_componentrevision as n WHERE n.fk_component = r.fk_component AND n.rowid > r.rowid)";
		$sql .= " ORDER BY declined_date ASC, r.rowid ASC";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$declined[] = array('revision_id' => (int) $obj->rowid, 'revision_ref' => $obj->ref, 'component_id' => (int) $obj->comp_id, 'component_ref' => $obj->comp_ref,
				'design_id' => (int) $obj->design_id, 'design_ref' => $obj->design_ref, 'socid' => (int) $obj->fk_soc, 'customer' => (string) $obj->socname, 'eco_id' => (int) $obj->fk_eco,
				'declined_by' => (string) $obj->customer_approval_by, 'declined_at' => $db->jdate($obj->declined_date),
				'declined_with' => ($obj->customer_approval_by === null || $obj->customer_approval_by === '' ? ($obj->declined_with !== null ? (string) $obj->declined_with : null) : null));
		}

		// Grants running out within 30 days with credits left
		$creditsexpiring = array();
		$sql = "SELECT g.rowid, g.fk_design, g.date_expiry, d.ref as design_ref, d.fk_soc, s.nom as socname FROM ".$db->prefix()."designtrace_creditgrant as g INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = g.fk_design LEFT JOIN ".$db->prefix()."societe as s ON s.rowid = d.fk_soc";
		$sql .= " WHERE g.status = ".((int) DesignTraceCredits::STATUS_ACTIVE)." AND g.date_expiry IS NOT NULL AND g.date_expiry <= '".$db->idate(dol_now() + 30 * 86400)."'".$hiddensql." ORDER BY g.date_expiry";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$left = DesignTraceCredits::grantRemaining($db, (int) $obj->rowid);
			if ($left > 0) {
				$creditsexpiring[] = array('grant_id' => (int) $obj->rowid, 'design_id' => (int) $obj->fk_design, 'design_ref' => $obj->design_ref, 'socid' => (int) $obj->fk_soc, 'customer' => (string) $obj->socname, 'credits' => $left, 'date_expiry' => (int) $db->jdate($obj->date_expiry));
			}
		}

		return array(
			'approvals' => $approvals,
			'declined' => $declined,
			'ecos' => $ecos,
			'licences' => $licences,
			'needs_update' => $needsupdate,
			'credits_expiring' => $creditsexpiring,
			'counts' => array('approvals' => count($approvals), 'ecos' => count($ecos), 'licences' => count($licences), 'needs_update' => count($needsupdate), 'declined' => count($declined), 'credit_decisions' => $creditdecisions, 'credits_expiring' => count($creditsexpiring)),
		);
	}

	/**
	 * Whether an ECO touches a design the user may not see (affected components, revision the request is about)
	 *
	 * @param	DoliDB		$db			Database handler
	 * @param	ChangeOrder	$eco		ECO
	 * @param	int[]		$hidden		Design ids the user cannot see (Design::getHiddenDesignIds())
	 * @return	bool
	 */
	public static function isEcoHidden($db, $eco, $hidden)
	{
		if (empty($hidden)) {
			return false;
		}
		$list = $db->sanitize(implode(',', array_map('intval', $hidden)));
		$sql = "SELECT 1 FROM ".$db->prefix()."designtrace_changeorder_component as ac INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = ac.fk_component";
		$sql .= " WHERE ac.fk_eco = ".((int) $eco->id)." AND c.fk_design IN (".$list.")";
		$sql .= " UNION SELECT 1 FROM ".$db->prefix()."designtrace_changeorder as e INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = e.fk_revision_source";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component WHERE e.rowid = ".((int) $eco->id)." AND c.fk_design IN (".$list.")";
		$resql = $db->query($sql);
		return $resql && $db->num_rows($resql) > 0;
	}

	/**
	 * Customers that reach at least one design, whatever the basis
	 *
	 * @param	DoliDB	$db		Database handler
	 * @return	int[]
	 */
	public static function getCustomersWithAccess($db)
	{
		$ids = array();
		foreach (DesignTraceClientAccess::getChannels() as $channel => $def) {
			if (!isModEnabled($def['module'])) {
				continue;
			}
			$sql = "SELECT DISTINCT d.fk_soc FROM ".$db->prefix()."element_element as ee INNER JOIN ".$db->prefix().$def['table']." as d ON d.rowid = ee.fk_source";
			$sql .= " WHERE ee.sourcetype = '".$db->escape($channel)."' AND ee.targettype = 'designtrace_componentrevision' AND d.fk_soc > 0";
			$sql .= " AND d.fk_statut NOT IN (".implode(',', array_map('intval', $def['hidden'])).")";
			$resql = $db->query($sql);
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$ids[(int) $obj->fk_soc] = (int) $obj->fk_soc;
			}
		}
		$resql = $db->query("SELECT DISTINCT fk_soc FROM ".$db->prefix()."designtrace_grant WHERE date_revoked IS NULL AND (date_expiry IS NULL OR date_expiry > '".$db->idate(dol_now())."')");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$ids[(int) $obj->fk_soc] = (int) $obj->fk_soc;
		}
		sort($ids);
		return array_values($ids);
	}

	/**
	 * Everything a customer sees of a design, plus the grants and why each file is shown or not
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$socid		Customer id
	 * @param	int		$designid	Design id
	 * @return	array<string,mixed>|null	The customer's design entry (as the customer API returns it) plus grants, files, licence; null if the customer has no access, current or ended
	 */
	public static function fetchCustomerView($db, $socid, $designid)
	{
		$view = DesignTraceLibrary::fetchDesign($db, $socid, $designid);
		if (!$view) {
			return null;
		}
		$view['grants'] = array();
		foreach (DesignTraceGrant::fetchForCustomer($db, $socid, $designid) as $grant) {
			$view['grants'][] = array('id' => (int) $grant->rowid, 'active' => (bool) $grant->active, 'whole_design' => ((int) $grant->whole_design === 1), 'date_expiry' => $grant->date_expiry ?: null,
				'date_revoked' => $grant->date_revoked ?: null, 'note' => (string) $grant->note, 'pins' => $grant->pins);
		}

		$access = DesignTraceLibrary::fetchAccess($db, $socid);
		$visible = array();
		foreach ((array) DesignTraceClientAccess::fetchVisibleFiles($db, $socid) as $row) {
			$visible[(int) $row->file_id] = true;
		}
		$revids = array();
		foreach (($access[(int) $designid]['revs'] ?? array()) as $ids) {
			$revids = array_merge($revids, $ids);
		}
		// A grant in force opens every release of its components, not only the pinned one: list those files too
		foreach (DesignTraceGrant::fetchOpenedRevisionIds($db, array_keys($access[(int) $designid]['granted'] ?? array())) as $ids) {
			$revids = array_merge($revids, $ids);
		}
		$revids = array_values(array_unique(array_map('intval', $revids)));
		$view['files'] = array();
		if (!empty($revids)) {
			$sql = "SELECT f.rowid, f.filename, f.role, f.visibility, f.sha256, r.rowid as rev_id, r.ref as rev_ref FROM ".$db->prefix()."designtrace_revisionfile as f";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = f.fk_revision WHERE r.rowid IN (".$db->sanitize(implode(',', array_map('intval', $revids))).") ORDER BY r.rowid, f.filename";
			$resql = $db->query($sql);
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$shown = isset($visible[(int) $obj->rowid]);
				$reason = '';
				if (!$shown) {
					if ((int) $obj->role === RevisionFile::ROLE_PRODUCTION) {
						$reason = 'production file';
					} elseif ((int) $obj->visibility === RevisionFile::VISIBILITY_HIDDEN) {
						$reason = 'hidden';
					} elseif ((int) $obj->role === RevisionFile::ROLE_SOURCE) {
						$reason = 'source not allowed by licence or ownership';
					} else {
						$reason = 'waits for completion';
					}
				}
				$view['files'][] = array('id' => (int) $obj->rowid, 'filename' => $obj->filename, 'revision_id' => (int) $obj->rev_id, 'revision_ref' => $obj->rev_ref, 'role' => (int) $obj->role,
					'visibility' => (int) $obj->visibility, 'sha256' => (string) $obj->sha256, 'shown_to_customer' => $shown, 'reason_not_shown' => $reason);
			}
		}
		$info = DesignTraceLicensing::fetchDesignLicence($db, $socid, $designid, DesignTraceLicensing::getForcedLicence($db, $socid, $designid));
		$view['licence'] = ($info && $info['licence'] && $info['version']) ? array('licence_ref' => $info['licence']->ref, 'version_ref' => $info['version']->ref, 'accepted' => !empty($info['acceptance']),
			'accepted_by' => (!empty($info['acceptance']) ? (string) $info['acceptance']->actor : ''), 'date_accept' => (!empty($info['acceptance']) ? (int) $info['acceptance']->date_accept : null)) : null;
		return $view;
	}

	/**
	 * Unlink a revision from a quote, order, ticket or project. A delivered order keeps its revisions
	 * (use "Update delivered revision").
	 *
	 * @param	DoliDB				$db			Database handler
	 * @param	ComponentRevision	$revision	Revision
	 * @param	string				$element	Key of DesignTraceDocLinks::getRules()
	 * @param	int					$docid		Document id
	 * @param	string				$error		Error message if KO
	 * @return	int							>0 if unlinked, 0 if there was no such link, <0 if refused or KO
	 */
	public static function unlinkRevision($db, $revision, $element, $docid, &$error)
	{
		global $langs;

		dol_include_once('/designtrace/class/doclinks.class.php');
		$langs->loadLangs(array('designtrace@designtrace', 'errors'));
		$rules = DesignTraceDocLinks::getRules();
		if (!isset($rules[$element])) {
			$error = $langs->trans('ErrorRecordNotFound');
			return -1;
		}
		$doc = DesignTraceDocLinks::fetchDocument($db, $element, (int) $docid);
		if (!$doc) {
			$error = $langs->trans('ErrorRecordNotFound');
			return -1;
		}
		if ($element == 'commande' && (int) $doc->status === 3) {
			$error = $langs->trans('ErrorDeliveredLinkLocked', $doc->ref);
			return -1;
		}
		$sql = "SELECT rowid FROM ".$db->prefix()."element_element WHERE sourcetype = '".$db->escape($doc->getElementType())."' AND fk_source = ".((int) $doc->id);
		$sql .= " AND targettype = '".$db->escape($revision->getElementType())."' AND fk_target = ".((int) $revision->id);
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;
		if (!$obj) {
			return 0;
		}
		return $revision->deleteObjectLinked(null, '', null, '', (int) $obj->rowid) > 0 ? 1 : -1;
	}

	/**
	 * Link a design to a quote or order of its customer (the design-level link: "Create design from a quote")
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	Design	$design		Design
	 * @param	string	$element	propal or commande
	 * @param	int		$docid		Document id
	 * @param	string	$error		Error message if KO
	 * @return	int					>0 if linked, <0 if refused or KO
	 */
	public static function linkDesign($db, $design, $element, $docid, &$error)
	{
		global $langs;

		$langs->loadLangs(array('designtrace@designtrace', 'errors'));
		$doc = DesignTraceLicensing::fetchDocument($db, $element, (int) $docid);
		if (!$doc) {
			$error = $langs->trans('ErrorRecordNotFound');
			return -1;
		}
		if ((int) $design->fk_soc > 0 && (int) $doc->socid !== (int) $design->fk_soc) {
			$error = $langs->trans('ErrorDesignOtherCustomer');
			return -1;
		}
		$resql = $db->query("SELECT rowid FROM ".$db->prefix()."element_element WHERE sourcetype = '".$db->escape($element)."' AND fk_source = ".((int) $doc->id)." AND targettype = 'designtrace_design' AND fk_target = ".((int) $design->id));
		if ($resql && $db->num_rows($resql) > 0) {
			return 1;
		}
		if (!$design->add_object_linked($element, (int) $doc->id)) {
			$error = $db->lasterror();
			return -1;
		}
		if ((int) $design->fk_soc <= 0) {
			$db->query("UPDATE ".$db->prefix()."designtrace_design SET fk_soc = ".((int) $doc->socid)." WHERE rowid = ".((int) $design->id));
		}
		return 1;
	}

	/**
	 * Every design, whoever it belongs to (a customer's, the workshop's own or shared), filtered and paged.
	 * Unlike a customer's library this is not limited to what one customer reaches: a design with no
	 * customer at all is listed too.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	User	$user		Staff user (confidential designs they cannot see are left out)
	 * @param	array	$filters	q (id, ref, label, customer name, component ref or label), customer ('none' = no customer,
	 *								else a third party id), ownership (customer|workshop|shared), status (draft|active|archived),
	 *								needs (approval|declined|eco|needs_update|licence|any), element (propal|commande|ticket|project, as
	 *								DesignTraceClientAccess::normaliseElement() gives) with docid, project (id), designer (user id), sort (updated|created|ref|label|customer), confidential (yes = only confidential, no = none)
	 * @param	int		$page		Page, from 0
	 * @param	int		$limit		Page size (1-200)
	 * @return	array<string,mixed>	total, page, limit, items: [{id, ref, label, status, ownership, confidential, socid, customer, project_id,
	 *								project_ref, designer_id, designer, licence_id, parts, assemblies, drawings, revisions, released,
	 *								date_creation, date_modification, needs {approval, declined, eco, needs_update, licence}, needs_action}]
	 *								(needs.licence is null unless the licence check was asked for with needs=licence or needs=any:
	 *								it reads every customer's library)
	 */
	public static function fetchDesignList($db, $user, $filters = array(), $page = 0, $limit = 25)
	{
		$limit = max(1, min(200, (int) $limit));
		$page = max(0, (int) $page);
		$p = $db->prefix();
		$hidden = Design::getHiddenDesignIds($db, $user);

		$needs = (string) ($filters['needs'] ?? '');
		$sets = self::fetchDesignNeeds($db, $hidden, in_array($needs, array('licence', 'any'), true));

		$where = array("d.entity IN (".getEntity('design').")");
		if (!empty($hidden)) {
			$where[] = "d.rowid NOT IN (".$db->sanitize(implode(',', array_map('intval', $hidden))).")";
		}

		$q = trim((string) ($filters['q'] ?? ''));
		if ($q !== '') {
			$like = "'%".$db->escape($db->escapeforlike($q))."%'";
			$or = array("d.ref LIKE ".$like, "d.label LIKE ".$like, "s.nom LIKE ".$like,
				"EXISTS (SELECT 1 FROM ".$p."designtrace_component as qc WHERE qc.fk_design = d.rowid AND (qc.ref LIKE ".$like." OR qc.label LIKE ".$like."))");
			if (ctype_digit($q) && strlen($q) <= 9) {
				$or[] = "d.rowid = ".((int) $q);
			}
			$where[] = "(".implode(" OR ", $or).")";
		}

		$customer = (string) ($filters['customer'] ?? '');
		if ($customer === 'none') {
			$where[] = "(d.fk_soc IS NULL OR d.fk_soc = 0)";
		} elseif ($customer !== '') {
			$where[] = "d.fk_soc = ".((int) $customer);
		}
		$ownership = array('customer' => Design::OWNERSHIP_CUSTOMER, 'workshop' => Design::OWNERSHIP_WORKSHOP, 'shared' => Design::OWNERSHIP_SHARED);
		if (!empty($filters['ownership']) && isset($ownership[$filters['ownership']])) {
			$where[] = "d.ownership = ".((int) $ownership[$filters['ownership']]);
		}
		$statuses = array('draft' => Design::STATUS_DRAFT, 'active' => Design::STATUS_VALIDATED, 'archived' => Design::STATUS_CANCELED);
		if (!empty($filters['status']) && isset($statuses[$filters['status']])) {
			$where[] = "d.status = ".((int) $statuses[$filters['status']]);
		}
		if (($filters['confidential'] ?? '') === 'yes') {
			$where[] = "d.confidential = 1";
		} elseif (($filters['confidential'] ?? '') === 'no') {
			$where[] = "(d.confidential = 0 OR d.confidential IS NULL)";
		}
		if (!empty($filters['project'])) {
			$where[] = "d.fk_project = ".((int) $filters['project']);
		}
		if (!empty($filters['designer'])) {
			$where[] = "d.fk_user_designer = ".((int) $filters['designer']);
		}

		// Linked to a document: the design itself (design-level link) or one of its revisions
		if (in_array($filters['element'] ?? '', array('propal', 'commande', 'ticket', 'project'), true) && (int) ($filters['docid'] ?? 0) > 0) {
			$type = $filters['element'];
			$docid = (int) $filters['docid'];
			$linked = "EXISTS (SELECT 1 FROM ".$p."element_element as ee WHERE ee.sourcetype = '".$db->escape($type)."' AND ee.fk_source = ".$docid;
			$linked .= " AND ee.targettype = 'designtrace_design' AND ee.fk_target = d.rowid)";
			$linked .= " OR EXISTS (SELECT 1 FROM ".$p."element_element as ee INNER JOIN ".$p."designtrace_componentrevision as lr ON lr.rowid = ee.fk_target";
			$linked .= " INNER JOIN ".$p."designtrace_component as lc ON lc.rowid = lr.fk_component WHERE ee.sourcetype = '".$db->escape($type)."' AND ee.fk_source = ".$docid;
			$linked .= " AND ee.targettype = 'designtrace_componentrevision' AND lc.fk_design = d.rowid)";
			if ($type === 'project') {
				$linked .= " OR d.fk_project = ".$docid;
			}
			$where[] = "(".$linked.")";
		}

		if ($needs !== '') {
			$ids = array();
			foreach ($sets as $key => $set) {
				if ($set !== null && ($needs === 'any' || $needs === $key)) {
					$ids += $set;
				}
			}
			$where[] = (empty($ids) ? "1 = 0" : "d.rowid IN (".$db->sanitize(implode(',', array_map('intval', array_keys($ids)))).")");
		}

		$orders = array('updated' => 'd.tms DESC', 'created' => 'd.date_creation DESC', 'ref' => 'd.ref ASC', 'label' => 'd.label ASC', 'customer' => 's.nom ASC');
		$order = $orders[$filters['sort'] ?? ''] ?? $orders['updated'];

		$from = " FROM ".$p."designtrace_design as d LEFT JOIN ".$p."societe as s ON s.rowid = d.fk_soc";
		$from .= " LEFT JOIN ".$p."projet as pr ON pr.rowid = d.fk_project LEFT JOIN ".$p."user as u ON u.rowid = d.fk_user_designer";
		$from .= " WHERE ".implode(" AND ", $where);

		$total = 0;
		$resql = $db->query("SELECT COUNT(*) as n".$from);
		if ($resql && ($obj = $db->fetch_object($resql))) {
			$total = (int) $obj->n;
		}

		$count = function ($type) use ($p) {
			return "(SELECT COUNT(*) FROM ".$p."designtrace_component as kc WHERE kc.fk_design = d.rowid AND kc.type = ".((int) $type).")";
		};
		$revs = function ($released) use ($p) {
			return "(SELECT COUNT(*) FROM ".$p."designtrace_componentrevision as kr INNER JOIN ".$p."designtrace_component as kk ON kk.rowid = kr.fk_component WHERE kk.fk_design = d.rowid".($released ? " AND kr.status = ".((int) ComponentRevision::STATUS_RELEASED) : "").")";
		};
		$sql = "SELECT d.rowid, d.ref, d.label, d.status, d.ownership, d.confidential, d.fk_soc, s.nom as socname, d.fk_project, pr.ref as project_ref,";
		$sql .= " d.fk_user_designer, u.firstname, u.lastname, u.login, d.fk_licence, d.date_creation, d.tms,";
		$sql .= " ".$count(Component::TYPE_PART)." as parts, ".$count(Component::TYPE_ASSEMBLY)." as assemblies, ".$count(Component::TYPE_DRAWING)." as drawings,";
		$sql .= " ".$revs(false)." as revisions, ".$revs(true)." as released";
		$sql .= $from." ORDER BY ".$order.", d.rowid DESC".$db->plimit($limit, $page * $limit);

		$items = array();
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$id = (int) $obj->rowid;
			$flags = array();
			foreach ($sets as $key => $set) {
				$flags[$key] = ($set === null ? null : isset($set[$id]));
			}
			$designer = trim($obj->firstname.' '.$obj->lastname);
			$items[] = array(
				'id' => $id, 'ref' => $obj->ref, 'label' => (string) $obj->label,
				'status' => array_search((int) $obj->status, $statuses, true) ?: 'draft',
				'ownership' => array_search((int) $obj->ownership, $ownership, true) ?: 'workshop',
				'confidential' => !empty($obj->confidential),
				'socid' => (int) $obj->fk_soc, 'customer' => (string) $obj->socname,
				'project_id' => (int) $obj->fk_project, 'project_ref' => (string) $obj->project_ref,
				'designer_id' => (int) $obj->fk_user_designer, 'designer' => ($designer !== '' ? $designer : (string) $obj->login),
				'licence_id' => (int) $obj->fk_licence,
				'parts' => (int) $obj->parts, 'assemblies' => (int) $obj->assemblies, 'drawings' => (int) $obj->drawings,
				'revisions' => (int) $obj->revisions, 'released' => (int) $obj->released,
				'date_creation' => $db->jdate($obj->date_creation), 'date_modification' => $db->jdate($obj->tms),
				'needs' => $flags,
				'needs_action' => in_array(true, $flags, true),
			);
		}
		return array('total' => $total, 'page' => $page, 'limit' => $limit, 'items' => $items);
	}

	/**
	 * Designs that need the workshop's attention, by reason (the same reasons as the triage queue)
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int[]	$hidden		Design ids the caller cannot see (Design::getHiddenDesignIds())
	 * @param	bool	$licences	Also work out designs whose licence is not accepted (reads every customer's library)
	 * @return	array<string,array<int,bool>|null>	approval, declined, eco, needs_update, licence: design id => true (licence is null if not asked for)
	 */
	private static function fetchDesignNeeds($db, $hidden, $licences)
	{
		$p = $db->prefix();
		$sets = array('approval' => array(), 'declined' => array(), 'eco' => array(), 'needs_update' => array(), 'licence' => null);
		$collect = function ($sql, $column = 'design_id') use ($db) {
			$ids = array();
			$resql = $db->query($sql);
			while ($resql && ($obj = $db->fetch_object($resql))) {
				if ((int) $obj->$column > 0) {
					$ids[(int) $obj->$column] = true;
				}
			}
			return $ids;
		};
		$revisions = " FROM ".$p."designtrace_componentrevision as r INNER JOIN ".$p."designtrace_component as c ON c.rowid = r.fk_component";

		$sets['approval'] = $collect("SELECT DISTINCT c.fk_design as design_id".$revisions." WHERE r.needs_approval = 1 AND r.status = ".((int) ComponentRevision::STATUS_INREVIEW)." AND r.customer_approval <> 1");
		$sets['declined'] = $collect("SELECT DISTINCT c.fk_design as design_id".$revisions." WHERE r.status = ".((int) ComponentRevision::STATUS_DECLINED)
			." AND NOT EXISTS (SELECT 1 FROM ".$p."designtrace_componentrevision as n WHERE n.fk_component = r.fk_component AND n.rowid > r.rowid)");
		$open = "e.status IN (".ChangeOrder::STATUS_DRAFT.", ".ChangeOrder::STATUS_APPROVED.", ".ChangeOrder::STATUS_IMPLEMENTED.")";
		$sets['eco'] = $collect("SELECT DISTINCT c.fk_design as design_id FROM ".$p."designtrace_changeorder as e INNER JOIN ".$p."designtrace_changeorder_component as ac ON ac.fk_eco = e.rowid"
			." INNER JOIN ".$p."designtrace_component as c ON c.rowid = ac.fk_component WHERE ".$open);
		$sets['eco'] += $collect("SELECT DISTINCT c.fk_design as design_id FROM ".$p."designtrace_changeorder as e INNER JOIN ".$p."designtrace_componentrevision as r ON r.rowid = e.fk_revision_source"
			." INNER JOIN ".$p."designtrace_component as c ON c.rowid = r.fk_component WHERE ".$open);
		foreach (ComponentLink::fetchFlagged($db) as $row) {
			$sets['needs_update'][(int) $row->design_id] = true;
			$sets['needs_update'][(int) $row->parent_design_id] = true;
		}

		if ($licences) {
			$sets['licence'] = array();
			foreach (self::getCustomersWithAccess($db) as $socid) {
				$page = 0;
				do {
					$library = DesignTraceLibrary::fetchLibrary($db, $socid, array(), $page, 200);
					foreach ($library['items'] as $item) {
						if ($item['flags']['licence'] && !$item['archived']) {
							$sets['licence'][(int) $item['id']] = true;
						}
					}
					$page++;
				} while ($library['total'] > $page * 200);
			}
		}
		return $sets;
	}

	/**
	 * Metrics for a period
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	User	$user	Staff user (confidential designs they cannot see are left out)
	 * @param	int		$from	Start (timestamp)
	 * @param	int		$to		End (timestamp)
	 * @return	array<string,mixed>	approval_turnaround and eco_cycle_time ({count, average_seconds, average_days}), designs_delivered_per_month
	 *								and revisions_released_per_month ([{month, count}]), cad_hours_per_design ([{design_id, ref, label, hours}])
	 */
	public static function fetchMetrics($db, $user, $from, $to)
	{
		$hidden = Design::getHiddenDesignIds($db, $user);
		$hiddensql = (empty($hidden) ? '' : " AND c.fk_design NOT IN (".$db->sanitize(implode(',', array_map('intval', $hidden))).")");
		$fromsql = "'".$db->idate((int) $from)."'";
		$tosql = "'".$db->idate((int) $to)."'";
		$avg = function (array $seconds) {
			$n = count($seconds);
			$a = $n ? (int) round(array_sum($seconds) / $n) : null;
			return array('count' => $n, 'average_seconds' => $a, 'average_days' => ($a === null ? null : round($a / 86400, 1)));
		};
		$month = function ($ts) {
			return dol_print_date($ts, '%Y-%m', 'gmt');
		};

		// Customer approval turnaround: review start to the first approval
		$seconds = array();
		$sql = "SELECT r.date_review, MIN(a.date_decision) as date_decision FROM ".$db->prefix()."designtrace_approval as a";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = a.fk_revision INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " WHERE a.decision = 1 AND r.date_review IS NOT NULL".$hiddensql." GROUP BY r.rowid, r.date_review HAVING MIN(a.date_decision) >= ".$fromsql." AND MIN(a.date_decision) <= ".$tosql;
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$seconds[] = max(0, $db->jdate($obj->date_decision) - $db->jdate($obj->date_review));
		}
		$turnaround = $avg($seconds);

		// ECO cycle time: raised to closed
		$seconds = array();
		$resql = $db->query("SELECT date_creation, date_closed FROM ".$db->prefix()."designtrace_changeorder WHERE status = ".ChangeOrder::STATUS_CLOSED." AND date_closed IS NOT NULL AND date_closed >= ".$fromsql." AND date_closed <= ".$tosql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$seconds[] = max(0, $db->jdate($obj->date_closed) - $db->jdate($obj->date_creation));
		}
		$cycle = $avg($seconds);

		// Revisions released per month
		$released = array();
		$sql = "SELECT r.date_release FROM ".$db->prefix()."designtrace_componentrevision as r INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " WHERE r.status IN (".ComponentRevision::STATUS_RELEASED.", ".ComponentRevision::STATUS_OBSOLETE.") AND r.date_release >= ".$fromsql." AND r.date_release <= ".$tosql.$hiddensql;
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$m = $month($db->jdate($obj->date_release));
			$released[$m] = ($released[$m] ?? 0) + 1;
		}

		// Designs delivered per month: an order completed or a grant given for a revision of the design
		$delivered = array();
		$sql = "SELECT dv.date_delivered as dt, c.fk_design FROM ".$db->prefix()."designtrace_delivered as dv INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = dv.fk_revision";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component WHERE dv.date_delivered >= ".$fromsql." AND dv.date_delivered <= ".$tosql.$hiddensql;
		$sql .= " UNION SELECT o.date_cloture as dt, c.fk_design FROM ".$db->prefix()."element_element as ee INNER JOIN ".$db->prefix()."commande as o ON o.rowid = ee.fk_source AND o.fk_statut = 3";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = ee.fk_target INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " WHERE ee.sourcetype = 'commande' AND ee.targettype = 'designtrace_componentrevision' AND o.date_cloture >= ".$fromsql." AND o.date_cloture <= ".$tosql.$hiddensql;
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$delivered[$month($db->jdate($obj->dt))][(int) $obj->fk_design] = true;
		}

		// CAD hours per design
		$hours = array();
		$sql = "SELECT t.fk_design, d.ref, d.label, SUM(et.element_duration) as secs FROM ".$db->prefix()."designtrace_time as t INNER JOIN ".$db->prefix()."element_time as et ON et.rowid = t.fk_element_time";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = t.fk_design WHERE t.fk_design > 0 AND et.element_date >= ".$fromsql." AND et.element_date <= ".$tosql;
		$sql .= (empty($hidden) ? '' : " AND d.rowid NOT IN (".$db->sanitize(implode(',', array_map('intval', $hidden))).")")." GROUP BY t.fk_design, d.ref, d.label ORDER BY secs DESC";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$hours[] = array('design_id' => (int) $obj->fk_design, 'ref' => $obj->ref, 'label' => (string) $obj->label, 'hours' => round(((float) $obj->secs) / 3600, 2));
		}

		ksort($released);
		ksort($delivered);
		$permonth = function (array $counts) {
			$rows = array();
			foreach ($counts as $m => $n) {
				$rows[] = array('month' => $m, 'count' => (is_array($n) ? count($n) : $n));
			}
			return $rows;
		};
		// Revision credits in the period: granted, used, expired and billed overages by type, and credits outstanding now
		$credits = array('granted' => 0, 'used' => 0, 'expired' => 0, 'waived' => 0, 'billed' => 0, 'outstanding' => 0);
		$sql = "SELECT l.type, SUM(l.amount) as total, COUNT(*) as n FROM ".$db->prefix()."designtrace_creditledger as l INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = l.fk_design";
		$sql .= " WHERE l.date_creation >= ".$fromsql." AND l.date_creation <= ".$tosql.(empty($hidden) ? '' : " AND d.rowid NOT IN (".$db->sanitize(implode(',', array_map('intval', $hidden))).")")." GROUP BY l.type";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$map = array('grant' => 'granted', 'use' => 'used', 'expire' => 'expired', 'waive' => 'waived', 'overage' => 'billed');
			if (isset($map[$obj->type])) {
				$credits[$map[$obj->type]] = ($obj->type === 'grant' || $obj->type === 'waive' || $obj->type === 'overage') ? (int) ($obj->type === 'grant' ? $obj->total : $obj->n) : abs((int) $obj->total);
			}
		}
		$resql = $db->query("SELECT SUM(l.amount) as total FROM ".$db->prefix()."designtrace_creditledger as l INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = l.fk_design".(empty($hidden) ? '' : " WHERE d.rowid NOT IN (".$db->sanitize(implode(',', array_map('intval', $hidden))).")"));
		$obj = $resql ? $db->fetch_object($resql) : null;
		$credits['outstanding'] = $obj ? (int) $obj->total : 0;

		return array('from' => (int) $from, 'to' => (int) $to, 'credits' => $credits, 'approval_turnaround' => $turnaround, 'eco_cycle_time' => $cycle,
			'designs_delivered_per_month' => $permonth($delivered), 'revisions_released_per_month' => $permonth($released), 'cad_hours_per_design' => $hours);
	}

	/**
	 * A design as the workshop sees it, whoever it is shared with: every component with every revision
	 * (drafts and in review too) and every file of each, as the customer view's tree is shaped.
	 *
	 * Components of other designs that the design's components link to are included as external. Which
	 * revisions count as delivered is worked out for one customer: the given one, else the design's.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	Design	$design		Design (the caller has checked the staff user may see it)
	 * @param	int		$socid		Customer the delivered flags are for (0 = the design's own customer)
	 * @return	array<string,mixed>	id, ref, label, tree (components, as GET customers/{socid}/designs/{designid}, each with `flag`: null, `needs_update` or `indirect`, and each revision with `links`: id, child_revision_id, child_component_id, type, qty), roots
	 */
	public static function fetchDesignOverview($db, $design, $socid = 0)
	{
		$designid = (int) $design->id;
		$socid = ((int) $socid > 0 ? (int) $socid : (int) $design->fk_soc);
		$delivered = ($socid > 0 ? DesignTraceLibrary::getDeliveredRevisionIds($db, $socid) : array());

		// The design's components, then the other designs' components they link to, until nothing new turns up
		$ids = array();
		$resql = $db->query("SELECT rowid FROM ".$db->prefix()."designtrace_component WHERE fk_design = ".$designid." ORDER BY rowid");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$ids[(int) $obj->rowid] = (int) $obj->rowid;
		}
		$childrows = array();
		// Capped: a design linked into a big shared library must not pull in the whole library
		for ($queue = array_values($ids); !empty($queue) && count($ids) < 500;) {
			// Every revision of the queued components, drafts and superseded ones too: a part linked only from a draft still shows
			$cur = array();
			$resql = $db->query("SELECT rowid FROM ".$db->prefix()."designtrace_componentrevision WHERE fk_component IN (".$db->sanitize(implode(',', array_map('intval', $queue))).")");
			while ($resql && ($o = $db->fetch_object($resql))) {
				$cur[] = (int) $o->rowid;
			}
			$queue = array();
			if (empty($cur)) {
				break;
			}
			$sql = "SELECT DISTINCT pr.fk_component as parent_comp, l.link_type, cr.fk_component as child_comp FROM ".$db->prefix()."designtrace_componentlink as l";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as pr ON pr.rowid = l.fk_parent";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as cr ON cr.rowid = l.fk_child";
			$sql .= " WHERE l.fk_parent IN (".$db->sanitize(implode(',', $cur)).")";
			$resql = $db->query($sql);
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$childrows[] = $obj;
				if (!isset($ids[(int) $obj->child_comp])) {
					$ids[(int) $obj->child_comp] = (int) $obj->child_comp;
					$queue[] = (int) $obj->child_comp;
				}
			}
		}
		$current = ComponentLink::getCurrentRevisionIds($db, array_values($ids));

		$nodes = array();
		$typenames = array(0 => 'part', 1 => 'assembly', 2 => 'drawing');
		if (!empty($ids)) {
			$in = $db->sanitize(implode(',', array_map('intval', array_values($ids))));
			$sql = "SELECT c.rowid, c.ref, c.label, c.type, c.drawing_type, c.fk_design, d.ref as design_ref FROM ".$db->prefix()."designtrace_component as c";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = c.fk_design WHERE c.rowid IN (".$in.") ORDER BY c.rowid";
			$resql = $db->query($sql);
			while ($resql && ($c = $db->fetch_object($resql))) {
				$nodes[(int) $c->rowid] = array('id' => (int) $c->rowid, 'ref' => $c->ref, 'label' => (string) $c->label, 'type' => $typenames[(int) $c->type] ?? 'part',
					'drawing_type' => ((int) $c->type === 2 ? (int) $c->drawing_type : null), 'design_id' => (int) $c->fk_design, 'design_ref' => $c->design_ref,
					'external' => ((int) $c->fk_design !== $designid), 'flag' => null, 'held_revision' => null, 'delivered_revision' => null,
					'current_revision' => (isset($current[(int) $c->rowid]) ? (int) $current[(int) $c->rowid] : null), 'newer_revision' => false, 'revisions' => array(), 'children' => array());
			}
			$files = array();
			$sql = "SELECT f.rowid, f.fk_revision, f.filename, f.role, f.format, f.filesize, f.sha256, f.visibility FROM ".$db->prefix()."designtrace_revisionfile as f";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = f.fk_revision WHERE r.fk_component IN (".$in.") ORDER BY f.fk_revision, f.filename";
			$resql = $db->query($sql);
			while ($resql && ($f = $db->fetch_object($resql))) {
				$files[(int) $f->fk_revision][] = array('id' => (int) $f->rowid, 'filename' => $f->filename, 'role' => (int) $f->role, 'format' => (string) $f->format,
					'size' => (int) $f->filesize, 'sha256' => (string) $f->sha256, 'visibility' => (int) $f->visibility);
			}
			$sql = "SELECT rowid, fk_component, rev, ref, status, date_release, customer_note FROM ".$db->prefix()."designtrace_componentrevision WHERE fk_component IN (".$in.") ORDER BY rowid";
			$resql = $db->query($sql);
			while ($resql && ($r = $db->fetch_object($resql))) {
				$comp = (int) $r->fk_component;
				if (!isset($nodes[$comp])) {
					continue;
				}
				$isdelivered = isset($delivered[(int) $r->rowid]);
				$nodes[$comp]['revisions'][] = array('id' => (int) $r->rowid, 'rev' => (string) $r->rev, 'ref' => (string) $r->ref, 'status' => (int) $r->status,
					'date_release' => $db->jdate($r->date_release), 'release_note' => (string) $r->customer_note, 'is_current' => ($nodes[$comp]['current_revision'] === (int) $r->rowid),
					'is_delivered' => $isdelivered, 'files' => $files[(int) $r->rowid] ?? array(), 'links' => array());
				if ($isdelivered) {
					$nodes[$comp]['delivered_revision'] = (int) $r->rowid;
				}
			}

			// What each revision links to: the exact child revision it pins, so a CAD tool fetches the right one
			$where = array();
			foreach ($nodes as $node) {
				foreach ($node['revisions'] as $rev) {
					$where[(int) $rev['id']] = (int) $node['id'];
				}
			}
			if ($where) {
				$linktypes = array(1 => 'uses', 2 => 'depicts', 3 => 'references');
				$sql = "SELECT l.rowid, l.fk_parent, l.fk_child, l.link_type, l.qty, cr.fk_component as child_comp FROM ".$db->prefix()."designtrace_componentlink as l";
				$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as cr ON cr.rowid = l.fk_child";
				$sql .= " WHERE l.fk_parent IN (".$db->sanitize(implode(',', array_keys($where))).") ORDER BY l.link_type, l.rowid";
				$resql = $db->query($sql);
				while ($resql && ($l = $db->fetch_object($resql))) {
					$compid = $where[(int) $l->fk_parent];
					foreach ($nodes[$compid]['revisions'] as $i => $rev) {
						if ($rev['id'] === (int) $l->fk_parent) {
							$nodes[$compid]['revisions'][$i]['links'][] = array('id' => (int) $l->rowid, 'child_revision_id' => (int) $l->fk_child, 'child_component_id' => (int) $l->child_comp,
								'type' => $linktypes[(int) $l->link_type] ?? 'references', 'qty' => ($l->qty === null ? null : (float) $l->qty));
							break;
						}
					}
				}
			}
		}
		// Needs update / indirectly affected, from the active links of each component's current revision
		$flagnames = array(ComponentLink::FLAG_NEEDS_UPDATE => 'needs_update', ComponentLink::FLAG_INDIRECT => 'indirect');
		foreach (ComponentLink::getComponentFlags($db, array_keys($nodes)) as $compid => $flag) {
			if (isset($nodes[$compid], $flagnames[$flag])) {
				$nodes[$compid]['flag'] = $flagnames[$flag];
			}
		}
		$childof = array();
		foreach ($childrows as $link) {
			$parent = (int) $link->parent_comp;
			$child = (int) $link->child_comp;
			if (!isset($nodes[$parent]) || !isset($nodes[$child]) || $parent === $child) {
				continue;
			}
			$nodes[$parent]['children'][] = array('component_id' => $child, 'link' => array(1 => 'uses', 2 => 'depicts', 3 => 'references')[(int) $link->link_type] ?? 'references');
			$childof[$child] = true;
		}
		$roots = array();
		foreach ($nodes as $compid => $node) {
			if (!isset($childof[$compid]) && !$node['external']) {
				$roots[] = $compid;
			}
		}
		return array('id' => $designid, 'ref' => (string) $design->ref, 'label' => (string) $design->label, 'tree' => array_values($nodes), 'roots' => $roots);
	}

	/**
	 * What happened on a design, for any customer: releases, approvals and change requests, licence
	 * acceptances, consent, downloads (staff previews left out) and grants, newest first.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$designid	Design id
	 * @param	int		$limit		Max entries (1-500)
	 * @return	array<int,array<string,mixed>>	date, type, design_id, design_ref, text, actor, soc_id (0 when not about one customer)
	 */
	public static function fetchDesignHistory($db, $designid, $limit = 100)
	{
		$limit = max(1, min(500, (int) $limit));
		$designid = (int) $designid;
		$resql = $db->query("SELECT ref FROM ".$db->prefix()."designtrace_design WHERE rowid = ".$designid);
		$obj = $resql ? $db->fetch_object($resql) : null;
		$ref = $obj ? (string) $obj->ref : '';
		$events = array();
		$add = function ($date, $type, $text, $actor, $socid = 0) use (&$events, $designid, $ref) {
			$events[] = array('date' => (int) $date, 'type' => $type, 'design_id' => $designid, 'design_ref' => $ref, 'text' => (string) $text, 'actor' => (string) $actor, 'soc_id' => (int) $socid);
		};

		$sql = "SELECT r.ref, r.date_release FROM ".$db->prefix()."designtrace_componentrevision as r INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " WHERE c.fk_design = ".$designid." AND r.status IN (".((int) ComponentRevision::STATUS_RELEASED).", ".((int) ComponentRevision::STATUS_OBSOLETE).") AND r.date_release IS NOT NULL";
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$add($db->jdate($o->date_release), 'release', $o->ref, '');
		}
		$sql = "SELECT a.decision, a.comment, a.actor, a.date_decision, a.fk_soc, r.ref FROM ".$db->prefix()."designtrace_approval as a";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = a.fk_revision INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " WHERE c.fk_design = ".$designid;
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$add($db->jdate($o->date_decision), ((int) $o->decision === DesignTraceProofApproval::DECISION_APPROVED ? 'approval' : 'changes_requested'), $o->ref.($o->comment ? ': '.$o->comment : ''), $o->actor, $o->fk_soc);
		}
		$sql = "SELECT a.actor, a.date_accept, a.fk_soc, v.ref FROM ".$db->prefix()."designtrace_licenceaccept as a LEFT JOIN ".$db->prefix()."designtrace_licenceversion as v ON v.rowid = a.fk_licenceversion WHERE a.fk_design = ".$designid;
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$add($db->jdate($o->date_accept), 'licence_accepted', $o->ref, $o->actor, $o->fk_soc);
		}
		$resql = $db->query("SELECT consent, actor, date_consent FROM ".$db->prefix()."designtrace_consent WHERE fk_design = ".$designid);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$add($db->jdate($o->date_consent), 'consent', ((int) $o->consent === DesignTracePortfolio::CONSENT_GRANTED ? 'granted' : 'refused'), $o->actor);
		}
		$sql = "SELECT dl.filename, dl.actor, dl.date_download, dl.fk_soc FROM ".$db->prefix()."designtrace_download as dl";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = dl.fk_revision INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " WHERE c.fk_design = ".$designid." AND dl.channel <> '".$db->escape(DesignTraceClientAccess::CHANNEL_ADMIN_PREVIEW)."' ORDER BY dl.date_download DESC, dl.rowid DESC".$db->plimit(500);
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$add($db->jdate($o->date_download), 'download', $o->filename, $o->actor, $o->fk_soc);
		}
		$resql = $db->query("SELECT rowid, fk_soc, date_creation, date_revoked FROM ".$db->prefix()."designtrace_grant WHERE fk_design = ".$designid);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$add($db->jdate($o->date_creation), 'grant_given', 'GRANT-'.$o->rowid, '', $o->fk_soc);
			if (!empty($o->date_revoked)) {
				$add($db->jdate($o->date_revoked), 'grant_revoked', 'GRANT-'.$o->rowid, '', $o->fk_soc);
			}
		}
		// Newest first; events at the same second keep the order they were gathered in
		foreach ($events as $i => $e) {
			$events[$i]['_i'] = $i;
		}
		usort($events, function ($a, $b) {
			return ($b['date'] <=> $a['date']) ?: ($a['_i'] <=> $b['_i']);
		});
		$events = array_slice($events, 0, $limit);
		foreach ($events as $i => $e) {
			unset($events[$i]['_i']);
		}
		return $events;
	}

	/**
	 * Differences between two revisions of a component, every file counted (hidden, source and
	 * production ones too). Files are matched by name without the component prefix, as in the customer's compare.
	 *
	 * @param	DoliDB	$db				Database handler
	 * @param	int		$componentid	Component id
	 * @param	int		$fromid			Older revision (0 = the one before the newer one)
	 * @param	int		$toid			Newer revision (0 = the current one, else the latest)
	 * @param	int		$socid			Customer the delivered flags are for (0 = the design's own customer)
	 * @return	array<string,mixed>|null	component_id, from, to, files; null if the component or a revision is not there, or there is nothing to compare
	 */
	public static function compareComponentRevisions($db, $componentid, $fromid = 0, $toid = 0, $socid = 0)
	{
		$componentid = (int) $componentid;
		$revs = array();
		$resql = $db->query("SELECT rowid, rev, ref, status, date_release, customer_note FROM ".$db->prefix()."designtrace_componentrevision WHERE fk_component = ".$componentid." ORDER BY rowid");
		while ($resql && ($o = $db->fetch_object($resql))) {
			$revs[(int) $o->rowid] = $o;
		}
		if (count($revs) < 1) {
			return null;
		}
		$currentids = ComponentLink::getCurrentRevisionIds($db, array($componentid));
		$current = (int) ($currentids[$componentid] ?? 0);
		$toid = (int) $toid ?: ($current ?: max(array_keys($revs)));
		if ((int) $fromid > 0) {
			$fromid = (int) $fromid;
		} else {
			$before = array_filter(array_keys($revs), function ($id) use ($toid) {
				return $id < $toid;
			});
			$fromid = $before ? max($before) : 0;
		}
		if (!isset($revs[$fromid]) || !isset($revs[$toid])) {
			return null;
		}
		$side = function ($revid) use ($db) {
			$out = array();
			$sql = "SELECT f.filename, f.sha256, f.filesize, c.ref as comp_ref FROM ".$db->prefix()."designtrace_revisionfile as f";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = f.fk_revision";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component WHERE f.fk_revision = ".((int) $revid);
			$resql = $db->query($sql);
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$name = (strpos($obj->filename, $obj->comp_ref.'-') === 0 ? substr($obj->filename, strlen($obj->comp_ref) + 1) : $obj->filename);
				$out[$name] = array('sha256' => (string) $obj->sha256, 'size' => (int) $obj->filesize);
			}
			return $out;
		};
		$old = $side($fromid);
		$new = $side($toid);
		$files = array();
		foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $name) {
			$name = (string) $name;
			if (!isset($old[$name])) {
				$change = 'added';
			} elseif (!isset($new[$name])) {
				$change = 'removed';
			} else {
				$change = ($old[$name]['sha256'] === $new[$name]['sha256'] ? 'unchanged' : 'changed');
			}
			$files[] = array('name' => $name, 'change' => $change, 'from' => $old[$name] ?? null, 'to' => $new[$name] ?? null);
		}
		usort($files, function ($a, $b) {
			return strcmp($a['name'], $b['name']);
		});
		if ((int) $socid <= 0) {
			$resql = $db->query("SELECT d.fk_soc FROM ".$db->prefix()."designtrace_design as d INNER JOIN ".$db->prefix()."designtrace_component as c ON c.fk_design = d.rowid WHERE c.rowid = ".$componentid);
			$o = $resql ? $db->fetch_object($resql) : null;
			$socid = $o ? (int) $o->fk_soc : 0;
		}
		$delivered = ((int) $socid > 0 ? DesignTraceLibrary::getDeliveredRevisionIds($db, (int) $socid) : array());
		$describe = function ($revid) use ($db, $revs, $current, $delivered) {
			$o = $revs[$revid];
			return array('id' => (int) $revid, 'rev' => (string) $o->rev, 'ref' => (string) $o->ref, 'status' => (int) $o->status, 'date_release' => $db->jdate($o->date_release),
				'release_note' => (string) $o->customer_note, 'is_current' => ($current === (int) $revid), 'is_delivered' => isset($delivered[(int) $revid]), 'files' => array());
		};
		return array('component_id' => $componentid, 'from' => $describe($fromid), 'to' => $describe($toid), 'files' => $files);
	}

	/**
	 * A revision file as the staff download endpoint needs it, in the shape of the customer's file rows
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$fileid		File id
	 * @return	stdClass|null		file_id, rev_id, rev_ref, filename, format, sha256, design_id, element, doc_id; null if there is no such file
	 */
	public static function fetchFileRow($db, $fileid)
	{
		$sql = "SELECT f.rowid as file_id, f.filename, f.format, f.sha256, r.rowid as rev_id, r.ref as rev_ref, c.fk_design as design_id, d.fk_soc FROM ".$db->prefix()."designtrace_revisionfile as f";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_componentrevision as r ON r.rowid = f.fk_revision";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = c.fk_design WHERE f.rowid = ".((int) $fileid);
		$resql = $db->query($sql);
		$obj = $resql ? $db->fetch_object($resql) : null;
		if (!$obj) {
			return null;
		}
		$obj->element = '';
		$obj->doc_id = 0;
		return $obj;
	}

	/**
	 * The folder where the files attached to a design are kept (the "Linked files" tab of its card)
	 *
	 * @param	Design	$design		Design
	 * @return	string				Directory path, '' if the module has no document folder
	 */
	public static function getDesignDocumentsDir($design)
	{
		global $conf;

		$entity = (empty($design->entity) ? $conf->entity : $design->entity);
		if (empty($design->ref) || empty($conf->designtrace->multidir_output[$entity])) {
			return '';
		}
		return $conf->designtrace->multidir_output[$entity].'/design/'.dol_sanitizeFileName($design->ref);
	}

	/**
	 * What is on the "Linked files" tab of a design in Dolibarr: the files attached to it and the links registered on it
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	Design	$design		Design (the caller has checked the staff user may see it)
	 * @return	array<string,mixed>	files (name, size, date), links (id, url, label, date)
	 */
	public static function fetchDesignDocuments($db, $design)
	{
		include_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
		include_once DOL_DOCUMENT_ROOT.'/core/class/link.class.php';

		$files = array();
		$dir = self::getDesignDocumentsDir($design);
		if ($dir !== '' && is_dir($dir)) {
			foreach (dol_dir_list($dir, 'files', 0, '', '(\.meta|_preview.*\.png)$', 'name', SORT_ASC, 0) as $f) {
				$files[] = array('name' => (string) $f['name'], 'size' => (int) $f['size'], 'date' => (int) $f['date']);
			}
		}
		$links = array();
		$list = array();
		$link = new Link($db);
		$link->fetchAll($list, 'design', (int) $design->id);
		foreach ($list as $l) {
			$links[] = array('id' => (int) $l->id, 'url' => (string) $l->url, 'label' => (string) $l->label, 'date' => (int) $db->jdate($l->datea));
		}
		return array('design_id' => (int) $design->id, 'files' => $files, 'links' => $links);
	}

	/**
	 * Every ECO, the internal ones too, for the migration to Makerledger
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	User	$user		Staff user (components of confidential designs they cannot see are left out)
	 * @param	string	$status		draft, approved, implemented, closed, cancelled or withdrawn; '' = every status
	 * @param	int		$page		Page, from 1 (anything lower is page 1)
	 * @param	int		$limit		Page size (1-200)
	 * @return	array<string,mixed>	total, page, limit, items: [{id, ref, summary, label, status, reason, type, request_type, requested_by,
	 *								round, soc_id, fk_soc, fk_project, fk_revision_source, fk_ticket, ticket_ref, fk_order_source,
	 *								fk_propal, shareable, request_text, created, date_approve, date_closed,
	 *								timeline [{type, round, actor, date, text}], components [{id, ref, label, design_id, design_ref, note}],
	 *								resulting_revisions [{id, ref, rev, component_id, date_release}],
	 *								credit {size_requested, size, outcome, public_note, design_id, rate_label, rate_amount, rate_ack_date}}]
	 *								Newest first. Unix seconds for dates, null when not set.
	 */
	public static function fetchEcoList($db, $user, $status = '', $page = 1, $limit = 25)
	{
		$limit = max(1, min(200, (int) $limit));
		$page = max(1, (int) $page);
		$p = $db->prefix();
		$date = function ($value) use ($db) {
			return ($value === null || $value === '') ? null : (int) $db->jdate($value);
		};

		$where = "e.entity IN (".getEntity('changeorder').")";
		$withdrawn = "EXISTS (SELECT 1 FROM ".$p."designtrace_changeorder_event as ev WHERE ev.fk_eco = e.rowid AND ev.type = 'withdrawn')";
		$filters = array(
			'draft' => "e.status = ".ChangeOrder::STATUS_DRAFT,
			'approved' => "e.status = ".ChangeOrder::STATUS_APPROVED,
			'implemented' => "e.status = ".ChangeOrder::STATUS_IMPLEMENTED,
			'closed' => "e.status = ".ChangeOrder::STATUS_CLOSED,
			'cancelled' => "e.status = ".ChangeOrder::STATUS_CANCELED." AND NOT ".$withdrawn,
			'withdrawn' => "e.status = ".ChangeOrder::STATUS_CANCELED." AND ".$withdrawn,
		);
		if ($status !== '' && isset($filters[$status])) {
			$where .= " AND ".$filters[$status];
		}

		$total = 0;
		$resql = $db->query("SELECT COUNT(*) as n FROM ".$p."designtrace_changeorder as e WHERE ".$where);
		if ($resql && ($obj = $db->fetch_object($resql))) {
			$total = (int) $obj->n;
		}

		$sql = "SELECT e.rowid, e.ref, e.label, e.status, e.reason, e.fk_soc, e.fk_project, e.description, e.round, e.shareable, e.request_type, e.requested_by,";
		$sql .= " e.fk_revision_source, e.fk_ticket, e.fk_order_source, e.fk_propal, e.date_creation, e.date_approve, e.date_closed,";
		$sql .= " e.credit_size_requested, e.credit_size, e.credit_outcome, e.fk_credit_design, e.credit_rate_label, e.credit_rate_amount, e.credit_rate_ack_date,";
		$sql .= " t.ref as ticket_ref";
		$sql .= " FROM ".$p."designtrace_changeorder as e LEFT JOIN ".$p."ticket as t ON t.rowid = e.fk_ticket";
		$sql .= " WHERE ".$where." ORDER BY e.rowid DESC".$db->plimit($limit, ($page - 1) * $limit);

		$rows = array();
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rows[(int) $obj->rowid] = $obj;
		}
		$ids = array_keys($rows);

		$timeline = array();
		$components = array();
		$revisions = array();
		$notes = array();
		if (!empty($ids)) {
			$in = $db->sanitize(implode(',', $ids));
			$resql = $db->query("SELECT fk_eco, round, type, actor, comment, date_event FROM ".$p."designtrace_changeorder_event WHERE fk_eco IN (".$in.") ORDER BY date_event ASC, rowid ASC");
			while ($resql && ($o = $db->fetch_object($resql))) {
				$timeline[(int) $o->fk_eco][] = array('type' => $o->type, 'round' => (int) $o->round, 'actor' => (string) $o->actor, 'date' => $date($o->date_event), 'text' => (string) $o->comment);
			}

			$hidden = array_flip(array_map('intval', Design::getHiddenDesignIds($db, $user)));
			$sql = "SELECT ec.fk_eco, ec.fk_component, ec.note, c.ref as comp_ref, c.label as comp_label, d.rowid as design_id, d.ref as design_ref";
			$sql .= " FROM ".$p."designtrace_changeorder_component as ec INNER JOIN ".$p."designtrace_component as c ON c.rowid = ec.fk_component";
			$sql .= " LEFT JOIN ".$p."designtrace_design as d ON d.rowid = c.fk_design WHERE ec.fk_eco IN (".$in.") ORDER BY c.ref";
			$resql = $db->query($sql);
			while ($resql && ($o = $db->fetch_object($resql))) {
				if (!isset($hidden[(int) $o->design_id])) {
					$components[(int) $o->fk_eco][] = array('id' => (int) $o->fk_component, 'ref' => $o->comp_ref, 'label' => (string) $o->comp_label,
						'design_id' => (int) $o->design_id, 'design_ref' => (string) $o->design_ref, 'note' => (string) $o->note);
				}
			}

			$sql = "SELECT r.fk_eco, r.rowid, r.ref, r.rev, r.fk_component, r.date_release FROM ".$p."designtrace_componentrevision as r";
			$sql .= " INNER JOIN ".$p."designtrace_component as c ON c.rowid = r.fk_component";
			$sql .= " WHERE r.fk_eco IN (".$in.") AND r.status IN (".ComponentRevision::STATUS_RELEASED.", ".ComponentRevision::STATUS_OBSOLETE.")";
			if (!empty($hidden)) {
				$sql .= " AND c.fk_design NOT IN (".$db->sanitize(implode(',', array_keys($hidden))).")";
			}
			$resql = $db->query($sql." ORDER BY r.ref");
			while ($resql && ($o = $db->fetch_object($resql))) {
				$revisions[(int) $o->fk_eco][] = array('id' => (int) $o->rowid, 'ref' => $o->ref, 'rev' => $o->rev, 'component_id' => (int) $o->fk_component, 'date_release' => $date($o->date_release));
			}

			// The note the customer saw on the credit decision (the latest use, waive or overage entry)
			$resql = $db->query("SELECT fk_eco, note_public FROM ".$p."designtrace_creditledger WHERE fk_eco IN (".$in.") AND type IN ('use', 'waive', 'overage') ORDER BY rowid ASC");
			while ($resql && ($o = $db->fetch_object($resql))) {
				$notes[(int) $o->fk_eco] = (string) $o->note_public;
			}
		}

		$reasons = array(ChangeOrder::REASON_CUSTOMER => 'customer', ChangeOrder::REASON_DEFECT => 'defect', ChangeOrder::REASON_IMPROVEMENT => 'improvement',
			ChangeOrder::REASON_COST => 'cost', ChangeOrder::REASON_MATERIAL => 'material', ChangeOrder::REASON_OTHER => 'other');
		$types = array(ChangeOrder::REQUEST_PROBLEM => 'problem', ChangeOrder::REQUEST_CHANGE => 'change');
		$sizes = array(DesignTraceCredits::SIZE_MINOR => 'minor', DesignTraceCredits::SIZE_MAJOR => 'major');
		$items = array();
		foreach ($rows as $id => $o) {
			$events = $timeline[$id] ?? array();
			$names = array(ChangeOrder::STATUS_DRAFT => 'draft', ChangeOrder::STATUS_APPROVED => 'approved', ChangeOrder::STATUS_IMPLEMENTED => 'implemented', ChangeOrder::STATUS_CLOSED => 'closed');
			if (isset($names[(int) $o->status])) {
				$state = $names[(int) $o->status];
			} else {
				$state = 'cancelled';
				foreach ($events as $event) {
					if ($event['type'] === 'withdrawn') {
						$state = 'withdrawn';
					}
				}
			}
			$items[] = array(
				'id' => $id, 'ref' => $o->ref, 'summary' => (string) $o->label, 'label' => (string) $o->label,
				'status' => $state, 'reason' => $reasons[(int) $o->reason] ?? 'other',
				'type' => $types[(int) $o->request_type] ?? '', 'request_type' => (int) $o->request_type,
				'requested_by' => (string) $o->requested_by, 'round' => (int) $o->round,
				'soc_id' => (int) $o->fk_soc, 'fk_soc' => (int) $o->fk_soc, 'fk_project' => (int) $o->fk_project,
				'fk_revision_source' => (int) $o->fk_revision_source, 'fk_ticket' => (int) $o->fk_ticket, 'ticket_ref' => (string) $o->ticket_ref,
				'fk_order_source' => (int) $o->fk_order_source, 'fk_propal' => (int) $o->fk_propal,
				'shareable' => ((int) $o->shareable === 1), 'request_text' => (string) $o->description,
				'created' => $date($o->date_creation), 'date_approve' => $date($o->date_approve), 'date_closed' => $date($o->date_closed),
				'timeline' => $events,
				'components' => $components[$id] ?? array(),
				'resulting_revisions' => $revisions[$id] ?? array(),
				'credit' => array(
					'size_requested' => $sizes[(int) $o->credit_size_requested] ?? '',
					'size' => $sizes[(int) $o->credit_size] ?? '',
					'outcome' => (string) $o->credit_outcome,
					'public_note' => $notes[$id] ?? '',
					'design_id' => (int) $o->fk_credit_design,
					'rate_label' => ($o->credit_rate_label !== null ? (string) $o->credit_rate_label : ''),
					'rate_amount' => ($o->credit_rate_amount !== null ? (float) $o->credit_rate_amount : null),
					'rate_ack_date' => $date($o->credit_rate_ack_date),
				),
			);
		}
		return array('total' => $total, 'page' => $page, 'limit' => $limit, 'items' => $items);
	}

	/**
	 * Every licence template with every version (draft, active and retired), for the migration to Makerledger
	 *
	 * @param	DoliDB	$db		Database handler
	 * @return	array<int,array<string,mixed>>	Templates by label: id, ref, label, description, status, versions [{id, ref, version,
	 *											status (draft, active or retired), wording_html, wording, permissions {personal, commercial,
	 *											resell, modify, source, exclusive, attribution, portfolio: bool}, change_note, created,
	 *											date_activation}], newest version first
	 */
	public static function fetchLicences($db)
	{
		$p = $db->prefix();
		$date = function ($value) use ($db) {
			return ($value === null || $value === '') ? null : (int) $db->jdate($value);
		};

		$templates = array();
		$resql = $db->query("SELECT rowid, ref, label, description, status FROM ".$p."designtrace_licence WHERE entity IN (".getEntity('licence').") ORDER BY label, rowid");
		while ($resql && ($o = $db->fetch_object($resql))) {
			$templates[(int) $o->rowid] = array('id' => (int) $o->rowid, 'ref' => $o->ref, 'label' => (string) $o->label, 'description' => (string) $o->description,
				'status' => (int) $o->status, 'versions' => array());
		}
		if (empty($templates)) {
			return array();
		}

		$names = array(LicenceVersion::STATUS_DRAFT => 'draft', LicenceVersion::STATUS_CURRENT => 'active', LicenceVersion::STATUS_SUPERSEDED => 'retired');
		$keys = LicenceVersion::getPermissionKeys();
		$sql = "SELECT rowid, ref, fk_licence, version, wording, change_note, date_activation, date_creation, status, ".implode(', ', $keys);
		$sql .= " FROM ".$p."designtrace_licenceversion WHERE fk_licence IN (".$db->sanitize(implode(',', array_keys($templates))).") ORDER BY version DESC, rowid DESC";
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$permissions = array();
			foreach ($keys as $key) {
				$permissions[substr($key, 5)] = ((int) $o->$key === 1);
			}
			$templates[(int) $o->fk_licence]['versions'][] = array(
				'id' => (int) $o->rowid, 'ref' => $o->ref, 'version' => (int) $o->version,
				'status' => $names[(int) $o->status] ?? 'retired',
				'wording_html' => (string) $o->wording, 'wording' => (string) $o->wording,
				'permissions' => $permissions, 'change_note' => (string) $o->change_note,
				'created' => $date($o->date_creation), 'date_activation' => $date($o->date_activation),
			);
		}
		return array_values($templates);
	}
}
