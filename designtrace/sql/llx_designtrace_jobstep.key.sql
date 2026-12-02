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

ALTER TABLE llx_designtrace_jobstep ADD INDEX idx_designtrace_jobstep_fk_output (fk_output);
ALTER TABLE llx_designtrace_jobstep ADD INDEX idx_designtrace_jobstep_fk_resource (fk_resource);
ALTER TABLE llx_designtrace_jobstep ADD CONSTRAINT llx_designtrace_jobstep_fk_output FOREIGN KEY (fk_output) REFERENCES llx_designtrace_joboutput(rowid);
ALTER TABLE llx_designtrace_jobmaterial ADD INDEX idx_designtrace_jobmaterial_fk_step (fk_step);
ALTER TABLE llx_designtrace_jobmaterial ADD CONSTRAINT llx_designtrace_jobmaterial_fk_step FOREIGN KEY (fk_step) REFERENCES llx_designtrace_jobstep(rowid);
ALTER TABLE llx_designtrace_jobattempt ADD UNIQUE INDEX uk_designtrace_jobattempt_num (fk_step, num);
ALTER TABLE llx_designtrace_jobattempt ADD CONSTRAINT llx_designtrace_jobattempt_fk_step FOREIGN KEY (fk_step) REFERENCES llx_designtrace_jobstep(rowid);

-- Phase 6 (machine queue), for databases created before it
ALTER TABLE llx_designtrace_jobstep ADD COLUMN queue_position integer;
ALTER TABLE llx_designtrace_jobstep ADD INDEX idx_designtrace_jobstep_queue (fk_resource, queue_position);

-- Labour time (planned per run on the step, actual on the attempt), for databases created before it
ALTER TABLE llx_designtrace_jobstep ADD COLUMN labour_minutes integer;
ALTER TABLE llx_designtrace_jobattempt ADD COLUMN labour_minutes integer;
ALTER TABLE llx_designtrace_jobstep ADD COLUMN fk_labour_service integer;
ALTER TABLE llx_designtrace_jobattempt ADD COLUMN fk_labour_service integer;
ALTER TABLE llx_designtrace_jobattempt ADD COLUMN labour_rate double(24,8);
ALTER TABLE llx_designtrace_jobstep ADD COLUMN fk_machine_service integer;
