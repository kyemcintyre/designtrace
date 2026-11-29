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

-- What a job took off the shelf (used or waste, per attempt) or put on it (finished outputs), with the stock movement
CREATE TABLE llx_designtrace_jobconsumption(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_job integer NOT NULL,
	fk_step integer,
	fk_attempt integer,
	fk_material integer,
	fk_output integer,
	fk_product integer NOT NULL,
	fk_warehouse integer,
	batch varchar(128),						-- lot or serial number
	qty double(24,8) NOT NULL,
	kind smallint NOT NULL,					-- 1 used, 2 waste, 3 produced (stock in)
	unit_cost double(24,8),					-- product average cost (PMP) when posted
	fk_stock_mouvement integer,				-- core stock movement, none when stock is not managed
	date_creation datetime NOT NULL,
	fk_user_creat integer NOT NULL
) ENGINE=innodb;
