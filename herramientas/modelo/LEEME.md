# Procesamiento de datos y modelo

Se ejecuta en tu computadora, no en Render. Predice si una respuesta será correcta (regresión logística y random forest,
validados con `GroupKFold` por participante). Es un modelo **exploratorio**.

## Una sola vez

```powershell
py -3.12 -m pip install -r herramientas/modelo/requirements.txt
```

## Probar con datos inventados

```powershell
py -3.12 herramientas/modelo/simular.py herramientas/salida_modelo_simulado.csv
```

```powershell
py -3.12 herramientas/modelo/modelo.py herramientas/salida_modelo_simulado.csv
```

## Con datos reales

1. En el panel: marca como prueba las cuentas del equipo (Participantes) y descarga **Respuestas (.csv)**.
2. Ejecuta (cambia la ruta por la del archivo descargado):

```powershell
py -3.12 herramientas/modelo/modelo.py C:/ruta/respuestas.csv --publicar
```

3. Si se publicó, sube `public/inc/modelo_riesgo.json` a GitHub. Desde ese momento el reporte muestra el nivel de riesgo.

Solo se publica con datos reales, al menos 20 participantes y AUC de 0,60 o más. Los resultados quedan en
`herramientas/salida_modelo/` (informe, coeficientes, datos limpios); esa carpeta no se sube a GitHub.

## Apartado «Modelo de riesgo» del panel

1. Una sola vez, ejecuta `sql/modelo_riesgo.sql` en el SQL Editor de Neon (crea tablas y vistas nuevas).
2. Descarga **Respuestas (.csv)** del panel y ejecuta:

```powershell
python herramientas/modelo/modelo_a_neon.py C:/ruta/respuestas.csv
```

3. Pega en Neon el `cargar_modelo.sql` generado. El panel muestra el estado y, si cumple los criterios obligatorios, las métricas.
