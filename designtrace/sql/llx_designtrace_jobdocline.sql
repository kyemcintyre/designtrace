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

-- Machine time lines a job put on its quote or order ("Add machine time"), so they are updated rather than added again
CREATE TABLE llx_designtrace_jobdocline(
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_job integer NOT NULL,
	element varchar(16) NOT NULL,			-- propal or commande
	fk_line integer NOT NULL,				-- propaldet or commandedet rowid
	fk_resource integer NOT NULL,			-- machine (> 0) or minus the labour service
	chargekey varchar(64)					-- m:<machine>:<service> or l:<service> (DesignTraceJobCost::machineKey()/labourKey())
) ENGINE=innodb;
