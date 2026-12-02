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

ALTER TABLE llx_designtrace_jobtemplate ADD INDEX idx_designtrace_jobtemplate_entity (entity);
ALTER TABLE llx_designtrace_jobtemplatestep ADD INDEX idx_designtrace_jobtemplatestep_fk_template (fk_template);
ALTER TABLE llx_designtrace_jobtemplatestep ADD CONSTRAINT llx_designtrace_jobtemplatestep_fk_template FOREIGN KEY (fk_template) REFERENCES llx_designtrace_jobtemplate(rowid);
ALTER TABLE llx_designtrace_jobtemplatematerial ADD INDEX idx_designtrace_jobtemplatematerial_fk_step (fk_templatestep);
ALTER TABLE llx_designtrace_jobtemplatematerial ADD CONSTRAINT llx_designtrace_jobtemplatematerial_fk_step FOREIGN KEY (fk_templatestep) REFERENCES llx_designtrace_jobtemplatestep(rowid);

-- Labour time of template steps, for databases created before it
ALTER TABLE llx_designtrace_jobtemplatestep ADD COLUMN labour_minutes integer;
ALTER TABLE llx_designtrace_jobtemplatestep ADD COLUMN fk_labour_service integer;
ALTER TABLE llx_designtrace_jobtemplatestep ADD COLUMN fk_machine_service integer;
