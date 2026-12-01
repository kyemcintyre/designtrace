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

-- Production job JOB-0001 (spec: Production jobs). Draft jobs are (PROVn); Ready gives the number.
CREATE TABLE llx_designtrace_job(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	ref varchar(128) NOT NULL,
	label varchar(255),
	job_type smallint DEFAULT 1 NOT NULL,	-- 1 customer order, 2 internal, 3 prototype, 4 rework
	fk_soc integer,
	fk_project integer,
	fk_commande integer,
	fk_propal integer,						-- quote a job was started from, before its order exists
	fk_ticket integer,
	billable smallint DEFAULT 1 NOT NULL,		-- rework: 1 billable, 0 warranty
	stock_in smallint DEFAULT 0 NOT NULL,		-- put finished outputs into stock on completion
	fk_warehouse integer,
	fk_source_job integer,					-- job its route was copied from
	description text,
	note_public text,
	note_private text,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer NOT NULL,
	fk_user_modif integer,
	date_ready datetime,
	fk_user_ready integer,
	date_done datetime,
	date_closed datetime,
	last_main_doc varchar(255),
	import_key varchar(14),
	model_pdf varchar(255),
	status integer DEFAULT 0 NOT NULL
) ENGINE=innodb;
