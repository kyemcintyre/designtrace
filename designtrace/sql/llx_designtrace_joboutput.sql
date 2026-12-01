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

-- What a job makes: an order line, a revision and a quantity, or a plain product
CREATE TABLE llx_designtrace_joboutput(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_job integer NOT NULL,
	position integer DEFAULT 0 NOT NULL,
	kind smallint NOT NULL,					-- 1 order line, 2 revision, 3 product
	fk_commandedet integer,
	fk_propaldet integer,					-- quote line, until the quote becomes an order
	fk_revision integer,
	fk_product integer,
	label varchar(255),
	qty double(24,8) DEFAULT 1 NOT NULL,
	qty_good double(24,8) DEFAULT 0 NOT NULL,
	qty_scrap double(24,8) DEFAULT 0 NOT NULL,
	qty_stocked double(24,8) DEFAULT 0 NOT NULL,	-- put into stock on completion
	date_creation datetime NOT NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;

-- An output that waits on others of the same job (an assembly on its milled PCB)
CREATE TABLE llx_designtrace_joboutput_dep(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_output integer NOT NULL,
	fk_depends_on integer NOT NULL
) ENGINE=innodb;
