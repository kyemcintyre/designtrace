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

ALTER TABLE llx_designtrace_job ADD UNIQUE INDEX uk_designtrace_job_ref (ref, entity);
ALTER TABLE llx_designtrace_job ADD INDEX idx_designtrace_job_status (status);
ALTER TABLE llx_designtrace_job ADD INDEX idx_designtrace_job_fk_soc (fk_soc);
ALTER TABLE llx_designtrace_job ADD INDEX idx_designtrace_job_fk_commande (fk_commande);
ALTER TABLE llx_designtrace_job ADD INDEX idx_designtrace_job_fk_ticket (fk_ticket);

-- Jobs started from a quote, for databases created before it
ALTER TABLE llx_designtrace_job ADD COLUMN fk_propal integer;
ALTER TABLE llx_designtrace_job ADD INDEX idx_designtrace_job_fk_propal (fk_propal);
