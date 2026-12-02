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

-- Route of one output: print, machine, post-process, paint, assemble, QC
CREATE TABLE llx_designtrace_jobstep(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_output integer NOT NULL,
	position integer DEFAULT 0 NOT NULL,
	label varchar(255) NOT NULL,
	type smallint DEFAULT 1 NOT NULL,		-- 1 print, 2 machine, 3 post-process, 4 paint, 5 assemble, 6 QC
	fk_resource integer,					-- machine (Dolibarr resource)
	planned_minutes integer,
	labour_minutes integer,				-- planned hands-on minutes per run (removal, sanding, painting, assembly)
	fk_labour_service integer,			-- service the labour is costed and charged with (empty = the default one)
	fk_machine_service integer,			-- service the machine time is charged with (empty = the machine's own)
	status smallint DEFAULT 0 NOT NULL,		-- 0 to do, 1 doing, 2 done, 3 skipped
	queue_position integer,					-- order in its machine's queue (empty = after the ordered ones)
	date_start datetime,
	date_end datetime,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;

-- Planned material per run of a step (filament g, resin ml, screws, PCBs, primer...)
CREATE TABLE llx_designtrace_jobmaterial(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_step integer NOT NULL,
	fk_product integer NOT NULL,
	qty_planned double(24,8) DEFAULT 0 NOT NULL,
	serial_required smallint DEFAULT 0 NOT NULL,
	reserve smallint DEFAULT 0 NOT NULL,
	note varchar(255),
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;

-- One run of a step
CREATE TABLE llx_designtrace_jobattempt(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_step integer NOT NULL,
	num integer NOT NULL,
	result smallint NOT NULL,				-- 1 success, 2 failed, 3 partial
	pct_complete integer DEFAULT 100 NOT NULL,
	qty_good double(24,8) DEFAULT 0 NOT NULL,
	qty_scrap double(24,8) DEFAULT 0 NOT NULL,
	machine_minutes integer,
	labour_minutes integer,					-- hands-on minutes actually spent
	fk_labour_service integer,				-- labour service when it was recorded (step's own, else the default)
	labour_rate double(24,8),				-- labour cost per hour when it was recorded (kept, so later setup changes never re-cost it)
	failure_reason varchar(32),
	note text,
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;
