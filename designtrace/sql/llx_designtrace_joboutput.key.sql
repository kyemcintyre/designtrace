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

ALTER TABLE llx_designtrace_joboutput ADD INDEX idx_designtrace_joboutput_fk_job (fk_job);
ALTER TABLE llx_designtrace_joboutput ADD INDEX idx_designtrace_joboutput_fk_revision (fk_revision);
ALTER TABLE llx_designtrace_joboutput ADD CONSTRAINT llx_designtrace_joboutput_fk_job FOREIGN KEY (fk_job) REFERENCES llx_designtrace_job(rowid);
ALTER TABLE llx_designtrace_joboutput_dep ADD UNIQUE INDEX uk_designtrace_joboutput_dep (fk_output, fk_depends_on);
ALTER TABLE llx_designtrace_joboutput_dep ADD CONSTRAINT llx_designtrace_joboutput_dep_fk_output FOREIGN KEY (fk_output) REFERENCES llx_designtrace_joboutput(rowid);
ALTER TABLE llx_designtrace_joboutput_dep ADD CONSTRAINT llx_designtrace_joboutput_dep_fk_depends_on FOREIGN KEY (fk_depends_on) REFERENCES llx_designtrace_joboutput(rowid);

-- Phase 2 (stock), for databases created before it
ALTER TABLE llx_designtrace_joboutput ADD COLUMN qty_stocked double(24,8) DEFAULT 0 NOT NULL;

-- Quote lines (jobs started from a quote), for databases created before them
ALTER TABLE llx_designtrace_joboutput ADD COLUMN fk_propaldet integer;
