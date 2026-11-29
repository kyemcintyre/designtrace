-- Copyright (C) 2026		Kye McIntyre
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see https://www.gnu.org/licenses/.

-- Bill extra (production jobs, phase 5): what was decided about the overruns of a billable job. Suggestions themselves
-- are computed live; a row records the part approved onto an invoice or dismissed.
CREATE TABLE llx_designtrace_jobcharge(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_job integer NOT NULL,
	kind smallint NOT NULL,					-- 1 material, 2 machine time
	fk_product integer,						-- material
	fk_resource integer,					-- machine
	qty double(24,8) NOT NULL,				-- material in its stock unit, machine time in minutes
	unit_price double(24,8),				-- per stock unit, or per hour for machine time (excl. tax)
	status smallint NOT NULL,				-- 1 approved onto an invoice, 2 dismissed
	fk_facture integer,
	fk_facturedet integer,
	note varchar(255),
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;
