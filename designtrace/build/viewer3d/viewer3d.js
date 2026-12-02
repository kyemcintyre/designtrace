/* Copyright (C) 2026		Kye McIntyre
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * 3D viewer of the Web portal's Design files page: shows one STL, OBJ or 3MF file, fetched from the page's own
 * view link, with orbit, zoom and pan. Bundled with three.js (MIT) into js/viewer3d.min.js by `npm run build`.
 */

import * as THREE from 'three';
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js';
import { STLLoader } from 'three/examples/jsm/loaders/STLLoader.js';
import { OBJLoader } from 'three/examples/jsm/loaders/OBJLoader.js';
import { ThreeMFLoader } from 'three/examples/jsm/loaders/3MFLoader.js';

function parse(format, buffer) {
	const material = new THREE.MeshStandardMaterial({ color: 0x9aa4b1, metalness: 0.1, roughness: 0.6 });
	if (format === 'stl') {
		return new THREE.Mesh(new STLLoader().parse(buffer), material);
	}
	if (format === 'obj') {
		const group = new OBJLoader().parse(new TextDecoder().decode(buffer));
		group.traverse((child) => {
			if (child.isMesh) {
				child.material = material;
			}
		});
		return group;
	}
	if (format === '3mf') {
		return new ThreeMFLoader().parse(buffer);
	}
	throw new Error('Unsupported format: ' + format);
}

function start(container) {
	const status = container.querySelector('.designtrace-viewer-status');
	const say = (text) => {
		if (status) {
			status.textContent = text;
		}
	};
	const renderer = new THREE.WebGLRenderer({ antialias: true });
	renderer.setPixelRatio(window.devicePixelRatio);
	container.appendChild(renderer.domElement);

	const scene = new THREE.Scene();
	scene.background = new THREE.Color(0xf4f5f7);
	scene.add(new THREE.HemisphereLight(0xffffff, 0x666666, 2));
	const sun = new THREE.DirectionalLight(0xffffff, 2);
	sun.position.set(1, 2, 3);
	scene.add(sun);

	const camera = new THREE.PerspectiveCamera(45, 1, 0.1, 100000);
	const controls = new OrbitControls(camera, renderer.domElement);
	controls.enableDamping = true;

	const resize = () => {
		const width = container.clientWidth || 600;
		const height = Math.max(320, Math.round(width * 0.6));
		renderer.setSize(width, height);
		camera.aspect = width / height;
		camera.updateProjectionMatrix();
	};
	window.addEventListener('resize', resize);
	resize();

	const animate = () => {
		controls.update();
		renderer.render(scene, camera);
		requestAnimationFrame(animate);
	};
	animate();

	fetch(container.dataset.url, { credentials: 'same-origin' })
		.then((response) => {
			if (!response.ok) {
				throw new Error(String(response.status));
			}
			return response.arrayBuffer();
		})
		.then((buffer) => {
			const object = parse(container.dataset.format, buffer);
			// Models are usually Z-up (CAD and slicers): stand them up, then center and frame them
			object.rotation.x = -Math.PI / 2;
			const box = new THREE.Box3().setFromObject(object);
			const center = box.getCenter(new THREE.Vector3());
			const size = box.getSize(new THREE.Vector3()).length() || 1;
			object.position.sub(center);
			scene.add(object);
			camera.near = size / 1000;
			camera.far = size * 100;
			camera.position.set(size * 0.6, size * 0.5, size * 0.8);
			camera.updateProjectionMatrix();
			controls.target.set(0, 0, 0);
			say('');
		})
		.catch(() => say(container.dataset.error || 'Error'));
}

document.querySelectorAll('.designtrace-viewer').forEach(start);
